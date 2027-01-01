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
 * The Moodle account of a simulated person: usable only while its sitting is played.
 *
 * A simulated person needs a real account, because its sitting goes through the real activity. The account is created
 * suspended and without a password. The claim of a sitting opens it with a password of its own, made for this execution
 * and handed only to the worker that holds the claim; the end of the execution suspends it again and ends its sessions.
 * What a claim did not close — a worker that died — the maintenance closes.
 *
 * Accounts of builds before 2026122800 are closed by the upgrade.
 *
 * Only accounts with the reserved address below are ever touched, never the account of a person.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class simulated_account {
    /** @var string The address domain of simulated people: reserved (RFC 2606), so no person's address ends in it. */
    public const DOMAIN = 'catlab.invalid';

    /** @var string Whether a sitting is played with an account: for a statement on the user table. */
    protected const PLAYED = 'SELECT 1
                         FROM {local_catquizlab_person} p
                         JOIN {local_catquizlab_attempt} a ON a.personid = p.id AND a.status = :running
                        WHERE p.moodleuserid = {user}.id';

    /** @var int How many accounts one maintenance run closes at most. */
    public const SWEEP = 2000;

    /**
     * Whether an account is one of a simulated person.
     *
     * @param \stdClass|false $user The account's row, with its address.
     * @return bool
     */
    public static function is($user): bool {
        return $user instanceof \stdClass && str_ends_with((string) $user->email, '@' . self::DOMAIN);
    }

    /**
     * The accounts of a run that no person of it has any more: a new generation of a sitting got a new one (renew()).
     *
     * Told by what the plugin alone gives an account: the run's stamp at the front of its name and the reserved address.
     *
     * @param int $runid The run.
     * @return int[]
     */
    public static function earlier(int $runid): array {
        global $DB;

        return array_map('intval', $DB->get_fieldset_sql(
            'SELECT u.id
               FROM {user} u
              WHERE u.deleted = 0 AND ' . $DB->sql_like('u.username', ':stamp') . '
                    AND ' . $DB->sql_like('u.email', ':address') . '
                    AND NOT EXISTS (SELECT 1 FROM {local_catquizlab_person} p WHERE p.moodleuserid = u.id)
           ORDER BY u.id',
            ['stamp' => $DB->sql_like_escape('catlab_r' . $runid . '_') . '%',
                'address' => '%@' . $DB->sql_like_escape(self::DOMAIN)]
        ));
    }

    /**
     * Open the account for one execution.
     *
     * The row is written directly: core's own function would write a "password updated" event for every sitting and
     * read the account twice, in the path every claim takes. The password is hashed by core.
     *
     * @param int $userid The simulated person's account.
     * @return string The password of this execution, or '' when the account is not a simulated person's.
     */
    public static function open(int $userid): string {
        global $DB;

        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0], 'id, email');
        if (!self::is($user)) {
            return '';
        }
        $password = random_string(32);
        $DB->update_record('user', (object) ['id' => $userid, 'suspended' => 0, 'timemodified' => time(),
            'password' => hash_internal_user_password($password, true)]);

        return $password;
    }

    /**
     * Close the account: suspended, its password worthless, its sessions ended — unless a sitting is played with it.
     *
     * Asked and done in one statement: a claim marks its sitting as played before it opens the account, so an account
     * opened for a new execution is never closed for the one before.
     *
     * @param int $userid The simulated person's account.
     * @return bool Whether it was open and is closed now.
     */
    public static function close(int $userid): bool {
        global $DB;

        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0], 'id, email, suspended');
        if (!$user || !self::is($user) || (int) $user->suspended === 1) {
            return false;
        }
        $DB->execute(
            'UPDATE {user} SET suspended = 1, password = :none, timemodified = :now
              WHERE id = :id AND NOT EXISTS (' . self::PLAYED . ')',
            ['none' => AUTH_PASSWORD_NOT_CACHED, 'now' => time(), 'id' => $userid,
                'running' => attempt_scheduler::STATUS_RUNNING]
        );
        if (!$DB->record_exists('user', ['id' => $userid, 'suspended' => 1])) {
            return false;
        }
        \core\session\manager::destroy_user_sessions($userid);

        return true;
    }

    /**
     * Close the account of a sitting that is no longer played.
     *
     * @param int $attemptid The sitting.
     * @return bool Whether it was open.
     */
    public static function close_of(int $attemptid): bool {
        global $DB;

        $userid = (int) $DB->get_field_sql(
            'SELECT p.moodleuserid
               FROM {local_catquizlab_attempt} a
               JOIN {local_catquizlab_person} p ON p.id = a.personid
              WHERE a.id = :id AND a.status <> :running',
            ['id' => $attemptid, 'running' => attempt_scheduler::STATUS_RUNNING]
        );

        return $userid > 0 && self::close($userid);
    }

    /**
     * Close the accounts that are open without a sitting being played: a worker died, a sitting was stopped.
     *
     * @param int $limit At most this many.
     * @return int How many were closed.
     */
    public static function sweep(int $limit = self::SWEEP): int {
        global $DB;

        // One at a time: two ticks at once waited for each other at every single account. Whoever comes second leaves it to
        // the first; what comes free meanwhile is the next tick's, a minute later.
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_accounts')->get_lock('sweep', 0);
        if (!$lock) {
            return 0;
        }
        $closed = 0;
        try {
            foreach (array_keys($DB->get_records_sql(self::idle_sql('id'), self::idle_params(), 0, $limit)) as $userid) {
                $closed += self::close((int) $userid) ? 1 : 0;
            }
        } finally {
            $lock->release();
        }

        return $closed;
    }

    /**
     * How many accounts are open without a sitting being played.
     *
     * @return int
     */
    public static function idle(): int {
        global $DB;

        return $DB->count_records_sql(self::idle_sql('COUNT(id)'), self::idle_params());
    }

    /**
     * The accounts open without a sitting being played.
     *
     * @param string $select What to select.
     * @return string
     */
    protected static function idle_sql(string $select): string {
        global $DB;

        return "SELECT $select
                  FROM {user}
                 WHERE suspended = 0 AND deleted = 0
                   AND " . $DB->sql_like('email', ':address') . "
                   AND NOT EXISTS (" . self::PLAYED . ')';
    }

    /**
     * The parameters of idle_sql().
     *
     * @return array<string, int|string>
     */
    protected static function idle_params(): array {
        return ['address' => '%@' . self::DOMAIN, 'running' => attempt_scheduler::STATUS_RUNNING];
    }
}
