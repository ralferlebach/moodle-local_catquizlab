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
 * An installation that runs experiments, towards the central one: send a finished run, ask for its figures (#203).
 *
 * Nothing is sent by itself: only `cli/hub_transfer.php`, run by whoever operates the server, calls this.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hub_client {
    /** @var int Being sent, or the answer never came. */
    public const PENDING = 0;

    /** @var int The hub has it. */
    public const ACCEPTED = 20;

    /** @var int The hub refused it or could not be reached. */
    public const FAILED = 40;

    /** @var string The direction of an entry on the node. */
    public const SENT = 'submit';

    /**
     * Send a finished run. The same run again is the same submission: the hub answers with what it has.
     *
     * @param int $runid The run.
     * @return array{accepted: bool, state: string, runref: string, message: string}
     * @throws \moodle_exception When it cannot be sent at all.
     */
    public static function submit(int $runid): array {
        global $DB;

        [$url, $token] = self::hub();
        $package = run_package::build($runid);
        $now = time();
        $key = ['direction' => self::SENT, 'sourcekey' => hash('sha256', $url), 'runref' => $package['runref']];
        $values = ['runid' => $runid, 'remotehost' => \core_text::substr($url, 0, 255), 'payloadhash' => $package['hash'],
            'bytes' => strlen($package['payload']), 'status' => self::PENDING, 'error' => null, 'timemodified' => $now];
        $id = (int) $DB->get_field('local_catquizlab_transfer', 'id', $key);
        if ($id) {
            $DB->update_record('local_catquizlab_transfer', (object) ($values + ['id' => $id]));
        } else {
            $id = (int) $DB->insert_record('local_catquizlab_transfer', (object) ($values + $key + ['timecreated' => $now]));
        }

        $answer = self::call($url, $token, 'local_catquizlab_hub_submit_run', [
            'payload' => $package['payload'], 'hash' => $package['hash']]);
        $accepted = !empty($answer['accepted']);
        $message = (string) ($answer['message'] ?? '');
        $DB->update_record('local_catquizlab_transfer', (object) ['id' => $id,
            'status' => $accepted ? self::ACCEPTED : self::FAILED, 'error' => $accepted ? null : $message,
            'timemodified' => time()]);

        return ['accepted' => $accepted, 'state' => (string) ($answer['state'] ?? ''), 'runref' => $package['runref'],
            'message' => $message];
    }

    /**
     * Ask for the figures of a run that was sent, and hold them against the ones here.
     *
     * @param int $runid The run.
     * @return array{available: bool, state: string, message: string, comparison: array{equal: int, different: string[]}|null}
     * @throws \moodle_exception When the hub cannot be asked.
     */
    public static function fetch(int $runid): array {
        global $DB;

        [$url, $token] = self::hub();
        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid], '*', MUST_EXIST);
        $answer = self::call($url, $token, 'local_catquizlab_hub_fetch_results', ['runref' => run_package::runref($run)]);
        $said = ['available' => !empty($answer['available']), 'state' => (string) ($answer['state'] ?? ''),
            'message' => (string) ($answer['message'] ?? ''), 'comparison' => null];
        if (!$said['available']) {
            return $said;
        }
        $theirs = json_decode((string) ($answer['resultsjson'] ?? ''), true);
        if (!is_array($theirs) || !is_array($theirs['results'] ?? null)) {
            throw new \moodle_exception('hub:noanswer', 'local_catquizlab', '', $url);
        }
        $columns = 'id, metric, scope, value, detailjson';
        $mine = array_map(
            static fn(\stdClass $row): array => (array) $row,
            array_values($DB->get_records('local_catquizlab_result', ['runid' => $runid], 'id', $columns))
        );
        $said['comparison'] = run_package::compare($mine, $theirs['results']);

        return $said;
    }

    /**
     * Where the hub is and the key to it.
     *
     * @return array{0: string, 1: string}
     * @throws \moodle_exception When there is none, this installation is one itself, or the way there is not encrypted.
     */
    protected static function hub(): array {
        hub::require_offered();
        if ((string) get_config('local_catquizlab', 'instancerole') === 'hub') {
            throw new \moodle_exception('hub:notanode', 'local_catquizlab');
        }
        $url = rtrim(trim((string) get_config('local_catquizlab', 'hub_url')), '/');
        $token = trim((string) get_config('local_catquizlab', 'hub_token'));
        if ($url === '' || $token === '') {
            throw new \moodle_exception('hub:notconfigured', 'local_catquizlab');
        }
        if (!preg_match('#^https://[^/?\#@]+(?:/[^?\#]*)?$#i', $url)) {
            throw new \moodle_exception('hub:nothttps', 'local_catquizlab');
        }

        return [$url, $token];
    }

    /**
     * Call a function of the hub. A redirect is not followed: the key is for this address only, and only for the hub that
     * can prove it is at it (http_client).
     *
     * @param string $url The hub.
     * @param string $token The key.
     * @param string $function The function.
     * @param string[] $params Its parameters.
     * @return array<mixed> Its answer, or ['message' => …] of a refusal.
     * @throws \moodle_exception When there is no answer that can be read.
     */
    protected static function call(string $url, string $token, string $function, array $params): array {
        $curl = http_client::make();
        $response = $curl->post(
            $url . '/webservice/rest/server.php',
            http_build_query($params + ['wstoken' => $token, 'wsfunction' => $function, 'moodlewsrestformat' => 'json'], '', '&'),
            ['CURLOPT_FOLLOWLOCATION' => 0, 'CURLOPT_MAXREDIRS' => 0, 'CURLOPT_CONNECTTIMEOUT' => 15, 'CURLOPT_TIMEOUT' => 600]
        );
        $answer = $curl->get_errno() === 0 ? json_decode((string) $response, true) : null;
        if (!is_array($answer)) {
            throw new \moodle_exception('hub:noanswer', 'local_catquizlab', '', $url);
        }

        return $answer;
    }
}
