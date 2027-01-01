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

/**
 * An HTTP client for the acceptance scripts (#121, #132): a real login, a real session, the server's real answers.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * A logged-in browser without a browser: one connection, its cookies in memory, every request through the web server.
 *
 * For the CLI acceptance scripts, which run on the server they test and check what its pages and downloads hand out.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class acceptance_client {
    /** @var \CurlHandle One connection, with its cookies in memory, for every request of this user. */
    protected \CurlHandle $ch;

    /** @var bool Whether to skip TLS verification (a self-signed test server). */
    protected bool $insecure;

    /**
     * A temporary user with a password, and the manager role in the system context where asked.
     *
     * @param string $kind A word for the user name.
     * @param bool $manager Whether to give the manager role.
     * @return array{0: \stdClass, 1: string} The user and the password.
     */
    public static function temporary_user(string $kind, bool $manager): array {
        global $CFG;
        require_once($CFG->dirroot . '/user/lib.php');

        $password = 'Cql#' . random_string(20) . '9a';
        $user = (object) ['username' => 'cqlaccept_' . $kind . '_' . strtolower(random_string(6)), 'password' => $password,
            'firstname' => 'Acceptance', 'lastname' => ucfirst($kind), 'email' => 'cqlaccept@example.invalid',
            'auth' => 'manual', 'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id];
        $user->id = core_compat::create_user($user, true, false);
        if ($manager) {
            $roles = get_archetype_roles('manager');
            $role = reset($roles);
            if ($role === false) {
                throw new \coding_exception('No role of the manager archetype to give the acceptance user');
            }
            role_assign((int) $role->id, $user->id, \context_system::instance()->id);
        }

        return [$user, $password];
    }

    /**
     * Remove a temporary user again.
     *
     * @param \stdClass $user The user from {@see temporary_user()}.
     * @return void
     */
    public static function remove_user(\stdClass $user): void {
        global $DB;
        $record = $DB->get_record('user', ['id' => $user->id]);
        if ($record) {
            delete_user($record);
        }
    }

    /**
     * Log in.
     *
     * @param string $username The user name.
     * @param string $password The password.
     * @param bool $insecure Skip TLS verification.
     */
    public function __construct(string $username, string $password, bool $insecure) {
        global $CFG;
        $this->insecure = $insecure;
        $ch = curl_init();
        if ($ch === false) {
            throw new \coding_exception('curl could not be initialised');
        }
        $this->ch = $ch;
        // An empty cookie file switches on curl's cookie engine without writing a file. A browser's user agent: Moodle
        // gives a request without one no session, and the login token then never matches.
        curl_setopt($this->ch, CURLOPT_COOKIEFILE, '');
        curl_setopt($this->ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (compatible; local_catquizlab acceptance)');
        $page = $this->get($CFG->wwwroot . '/login/index.php')['body'];
        preg_match('/name="logintoken" value="([^"]+)"/', $page, $m);
        $this->get($CFG->wwwroot . '/login/index.php', ['username' => $username, 'password' => $password,
            'logintoken' => $m[1] ?? '']);
    }

    /**
     * A query string with a plain "&".
     *
     * Moodle sets arg_separator.output to "&amp;" for its pages; a request built with it loses every parameter after the
     * first — the login, for one, then fails on its token.
     *
     * @param mixed[] $params The parameters.
     * @return string
     */
    public static function query(array $params): string {
        return http_build_query($params, '', '&');
    }

    /**
     * Fetch a URL, GET or POST.
     *
     * @param string $url The URL.
     * @param mixed[]|null $post Fields to post.
     * @param string[] $headers Extra request headers, "Name: value".
     * @return array{status: int, type: string, disposition: string, body: string, seconds: float, ttfb: float}
     */
    public function get(string $url, ?array $post = null, array $headers = []): array {
        if ($url === '') {
            throw new \coding_exception('acceptance_client::get() without a URL');
        }
        $received = [];
        $ch = $this->ch;
        curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 900, CURLOPT_HTTPGET => true, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => !$this->insecure, CURLOPT_SSL_VERIFYHOST => $this->insecure ? 0 : 2,
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $ch, string $line) use (&$received): int {
                $at = strpos($line, ':');
                if ($at !== false) {
                    $received[strtolower(trim(substr($line, 0, $at)))] = trim(substr($line, $at + 1));
                }
                return strlen($line);
            }]);
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, self::query($post));
        }
        $start = microtime(true);
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return ['status' => $status, 'type' => (string) ($received['content-type'] ?? ''),
            'disposition' => (string) ($received['content-disposition'] ?? ''), 'body' => $body,
            'seconds' => round(microtime(true) - $start, 2),
            // To the first byte, in milliseconds (the UI benchmark, #199).
            'ttfb' => round((float) curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME) * 1000, 1)];
    }

    /**
     * Call a web service as a page does: JSON by POST.
     *
     * @param string $url The service's address with the session key.
     * @param string $body The calls.
     * @return array{status: int, type: string, disposition: string, body: string, seconds: float, ttfb: float}
     */
    public function post_json(string $url, string $body): array {
        $start = microtime(true);
        $ch = $this->json_handle($url, $body);
        $answer = (string) curl_exec($ch);

        return ['status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'type' => 'application/json', 'disposition' => '',
            'body' => $answer, 'seconds' => round(microtime(true) - $start, 2),
            'ttfb' => round((float) curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME) * 1000, 1)];
    }

    /**
     * Several readers calling a service at once, each asking again when it has its answer.
     *
     * @param string $url The address.
     * @param string $body The calls.
     * @param int $readers How many.
     * @param int $rounds How often each asks.
     * @return float[] Milliseconds of every answer.
     */
    public function parallel(string $url, string $body, int $readers, int $rounds): array {
        $times = [];
        for ($round = 0; $round < $rounds; $round++) {
            $multi = curl_multi_init();
            $handles = [];
            for ($i = 0; $i < $readers; $i++) {
                $handles[$i] = $this->json_handle($url, $body);
                curl_multi_add_handle($multi, $handles[$i]);
            }
            do {
                curl_multi_exec($multi, $running);
                curl_multi_select($multi, 0.05);
            } while ($running > 0);
            foreach ($handles as $ch) {
                $times[] = round((float) curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000, 1);
                curl_multi_remove_handle($multi, $ch);
            }
            curl_multi_close($multi);
        }

        return $times;
    }

    /**
     * A request of its own with this session's cookies.
     *
     * @param string $url The address.
     * @param string $body The JSON.
     * @return \CurlHandle
     */
    protected function json_handle(string $url, string $body): \CurlHandle {
        $ch = $url === '' ? false : curl_init($url);
        if ($ch === false || $url === '') {
            throw new \coding_exception('curl could not be initialised');
        }
        $cookies = [];
        foreach ((array) curl_getinfo($this->ch, CURLINFO_COOKIELIST) as $line) {
            $fields = explode("\t", (string) $line);
            $cookies[] = ($fields[5] ?? '') . '=' . ($fields[6] ?? '');
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 900, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_SSL_VERIFYPEER => !$this->insecure,
            CURLOPT_SSL_VERIFYHOST => $this->insecure ? 0 : 2,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; local_catquizlab acceptance)']);
        $cookie = implode('; ', $cookies);
        if ($cookie !== '') {
            curl_setopt($ch, CURLOPT_COOKIE, $cookie);
        }

        return $ch;
    }

    /**
     * The session key of the logged-in session, from a page.
     *
     * @return string
     */
    public function sesskey(): string {
        global $CFG;
        preg_match('/"sesskey":"([^"]+)"/', $this->get($CFG->wwwroot . '/my/')['body'], $m);

        return $m[1] ?? '';
    }
}
