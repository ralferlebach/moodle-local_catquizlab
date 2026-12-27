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
 * One REST request to Moodle's web service, timed inside itself (#183 AK04): the router of the web server cli/phase_profile.php
 * starts for its own requests and ends after them. Not to be called otherwise.
 *
 * The request is Moodle's own — its setup, its REST server with the token, the user, the rights and the function —; what is
 * added is the time at which each part ends, one line per request in the file CATQUIZLAB_PHASE_LOG names. The parts are of one
 * request and follow one another, so they add up to it; none is the difference of two requests.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal,moodle.Files.RequireLogin
$phasestart = hrtime(true);
$phaselog = (string) getenv('CATQUIZLAB_PHASE_LOG');
if (PHP_SAPI !== 'cli-server' || $phaselog === '') {
    exit(1);
}

// Asked by the name of the site's own server, on another port: without this Moodle sends the caller there.
$_SERVER['SERVER_PORT'] = (string) (parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_PORT) ?? 80);

define('NO_DEBUG_DISPLAY', true);
define('WS_SERVER', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->dirroot . '/webservice/rest/locallib.php');

if (!webservice_protocol_is_enabled('rest')) {
    header('HTTP/1.0 403 Forbidden');
    exit;
}

/**
 * Moodle's REST server that notes when each part of the request ends.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class local_catquizlab_phase_server extends webservice_rest_server {
    /** @var int When the part in hand began. */
    public int $since = 0;

    /** @var string The file the line goes to. */
    public string $log = '';

    /** @var int The queries sent before the part in hand. */
    protected int $queries = 0;

    /** @var array<string, array{ms: float, queries: int}> The parts so far. */
    protected array $parts = [];

    /**
     * A part ends now, and the next begins.
     *
     * @param string $part Its name.
     * @return void
     */
    protected function ends(string $part): void {
        global $DB;

        $now = hrtime(true);
        $sent = $DB->perf_get_queries();
        $this->parts[$part] = ['ms' => ($now - $this->since) / 1e6, 'queries' => $sent - $this->queries];
        [$this->since, $this->queries] = [$now, $sent];
    }

    /**
     * The token and its user; before it, Moodle's setup and the reading of the request.
     *
     * @return void
     */
    protected function authenticate_user() {
        $this->ends('setup');
        parent::authenticate_user();
        $this->ends('token and user');
    }

    /**
     * The function, and whether this user may call it.
     *
     * @return void
     */
    protected function load_function_info() {
        parent::load_function_info();
        $this->ends('function and rights');
    }

    /**
     * The function itself; before it, Moodle's event of the call and the language.
     *
     * @return void
     */
    protected function execute() {
        $this->ends('event of the call');
        parent::execute();
        $this->ends('the oracle');
    }

    /**
     * The end: the answer is sent.
     *
     * @param \Exception|null $exception What went wrong, if anything: then there is no line.
     * @return void
     */
    protected function session_cleanup($exception = null) {
        parent::session_cleanup($exception);
        $this->ends('answer');
        if ($exception === null) {
            file_put_contents($this->log, json_encode($this->parts) . "\n", FILE_APPEND | LOCK_EX);
        }
    }
}

$phaseserver = new local_catquizlab_phase_server((string) WEBSERVICE_AUTHMETHOD_PERMANENT_TOKEN);
$phaseserver->since = $phasestart;
$phaseserver->log = $phaselog;
$phaseserver->run();
