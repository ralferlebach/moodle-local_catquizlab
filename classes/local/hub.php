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
 * The central installation: it takes finished runs of other installations, computes their figures anew and keeps both (#203).
 *
 * Who sends is the account of the web service call, one per installation; what a package says about its origin is told but
 * not trusted. An account sees and repeats its own runs only: two installations may call a cell the same. The same package
 * again is answered with what is known of it; another package for a run already here is refused, never merged.
 *
 * Runs of others are kept apart from the runs of this installation: as one entry and the package itself, not as experiments,
 * people and sittings that every page, clean-up and engine call here would have to tell from its own.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hub {
    /** @var int Received, figures not computed yet. */
    public const PENDING = 0;

    /** @var int Its figures are here. */
    public const READY = 20;

    /** @var int Computing failed; it is tried again. */
    public const FAILED = 40;

    /** @var string The direction of an entry on the hub. */
    public const RECEIVED = 'receive';

    /** @var string The file area of the packages. */
    public const FILEAREA = 'hubpackage';

    /** @var \Closure|null Test seam: called with the entry's id before its transaction commits. */
    public static ?\Closure $beforecommit = null;

    /**
     * That the operator offers the handing on of runs here at all (#203): off unless the site says so, whatever else is set.
     *
     * An installation that was a hub or had one before this switch existed has no value for it, and is off after the upgrade:
     * its role, address, key and service stay as they are and do nothing.
     *
     * @return void
     * @throws \moodle_exception
     */
    public static function require_offered(): void {
        if (!get_config('local_catquizlab', 'hub_offered')) {
            throw new \moodle_exception('hub:notoffered', 'local_catquizlab');
        }
    }

    /**
     * That this installation is a hub at all: off unless the site says so.
     *
     * @return void
     * @throws \moodle_exception
     */
    public static function require_role(): void {
        self::require_offered();
        if ((string) get_config('local_catquizlab', 'instancerole') !== 'hub') {
            throw new \moodle_exception('hub:notahub', 'local_catquizlab');
        }
    }

    /**
     * Take a package.
     *
     * @param string $payload The package.
     * @param string $hash Its SHA-256.
     * @param int $userid The account that sends it.
     * @return \stdClass The entry.
     * @throws \moodle_exception When it is refused; nothing is kept then.
     */
    public static function receive(string $payload, string $hash, int $userid): \stdClass {
        global $DB;

        self::require_role();
        $data = run_package::read($payload, $hash);
        $key = ['direction' => self::RECEIVED, 'sourcekey' => self::source($userid), 'runref' => $data['runref']];
        $known = $DB->get_record('local_catquizlab_transfer', $key);
        if (!$known) {
            try {
                return self::store($data, $payload, $hash, $userid, $key);
            } catch (\dml_write_exception $e) {
                // The same run at the same moment: the unique key let one of the two in.
                $known = $DB->get_record('local_catquizlab_transfer', $key);
                if (!$known) {
                    throw $e;
                }
            }
        }
        if (!hash_equals((string) $known->payloadhash, $hash)) {
            throw new \moodle_exception('hub:conflict', 'local_catquizlab', '', $data['runref']);
        }
        if ((int) $known->status !== self::READY) {
            \local_catquizlab\task\hub_compute::queue((int) $known->id);
        }

        return $known;
    }

    /**
     * Keep a package: entry, file and the task that computes its figures, all or none.
     *
     * @param mixed[] $data Its parts.
     * @param string $payload The package.
     * @param string $hash Its SHA-256.
     * @param int $userid The account.
     * @param string[] $key What identifies the entry.
     * @return \stdClass
     */
    protected static function store(array $data, string $payload, string $hash, int $userid, array $key): \stdClass {
        global $DB;

        $now = time();
        $id = 0;
        $transaction = $DB->start_delegated_transaction();
        try {
            $id = (int) $DB->insert_record('local_catquizlab_transfer', (object) ($key + [
                'remotehost' => $data['source']['instance'], 'payloadhash' => $hash, 'status' => self::PENDING,
                'sourceuserid' => $userid, 'bytes' => strlen($payload), 'timecreated' => $now, 'timemodified' => $now]));
            get_file_storage()->create_file_from_string(self::file_of($id), $payload);
            \local_catquizlab\task\hub_compute::queue($id);
            if (self::$beforecommit !== null) {
                (self::$beforecommit)($id);
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }

        return $DB->get_record('local_catquizlab_transfer', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Compute the figures of a package and compare them with those it came with.
     *
     * Replaces what an earlier attempt left; an entry is ready only together with its figures.
     *
     * @param int $id The entry.
     * @return bool Whether there was anything to compute.
     */
    public static function compute(int $id): bool {
        global $DB;

        $entry = $DB->get_record('local_catquizlab_transfer', ['id' => $id, 'direction' => self::RECEIVED]);
        if (!$entry || (int) $entry->status === self::READY) {
            return false;
        }
        try {
            $file = self::file_of($id);
            $stored = get_file_storage()->get_file(
                (int) $file['contextid'],
                (string) $file['component'],
                (string) $file['filearea'],
                $id,
                (string) $file['filepath'],
                (string) $file['filename']
            );
            if (!$stored instanceof \stored_file) {
                throw new \moodle_exception('hub:nopackage', 'local_catquizlab', '', $id);
            }
            // Read as strictly as on arrival: what lies in the file area is held to the hash of the entry.
            $data = run_package::read($stored->get_content(), (string) $entry->payloadhash);
            $figures = run_package::figures($data);
            $change = ['status' => self::READY, 'error' => null, 'resultjson' => json_encode([
                'results' => $figures,
                'comparison' => run_package::compare($figures, $data['results']),
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
        } catch (\Throwable $e) {
            $DB->update_record('local_catquizlab_transfer', (object) ['id' => $id, 'status' => self::FAILED,
                'error' => \core_text::substr($e->getMessage(), 0, 1000), 'timemodified' => time()]);
            throw $e;
        }
        $DB->update_record('local_catquizlab_transfer', (object) ($change + ['id' => $id, 'timemodified' => time()]));

        return true;
    }

    /**
     * An account's own entry of a run.
     *
     * @param string $runref The run.
     * @param int $userid The account.
     * @return \stdClass|null
     */
    public static function find(string $runref, int $userid): ?\stdClass {
        global $DB;

        self::require_role();

        return $DB->get_record('local_catquizlab_transfer', ['direction' => self::RECEIVED,
            'sourcekey' => self::source($userid), 'runref' => $runref]) ?: null;
    }

    /**
     * Remove an entry and its package. The same run can be sent again afterwards.
     *
     * @param int $id The entry.
     * @return bool Whether there was one.
     */
    public static function remove(int $id): bool {
        global $DB;

        if (!$DB->record_exists('local_catquizlab_transfer', ['id' => $id, 'direction' => self::RECEIVED])) {
            return false;
        }
        $transaction = $DB->start_delegated_transaction();
        $DB->delete_records('local_catquizlab_transfer', ['id' => $id]);
        get_file_storage()->delete_area_files(\context_system::instance()->id, 'local_catquizlab', self::FILEAREA, $id);
        $transaction->allow_commit();

        return true;
    }

    /**
     * An account as the source of runs. The key stays when the account is forgotten, and does not say whose it was.
     *
     * @param int $userid The account.
     * @return string
     */
    protected static function source(int $userid): string {
        return hash('sha256', get_site_identifier() . ':hub-source:' . $userid);
    }

    /**
     * Where the package of an entry lies.
     *
     * @param int $id The entry.
     * @return array<string, int|string>
     */
    protected static function file_of(int $id): array {
        return ['contextid' => \context_system::instance()->id, 'component' => 'local_catquizlab', 'filearea' => self::FILEAREA,
            'itemid' => $id, 'filepath' => '/', 'filename' => 'run.json'];
    }
}
