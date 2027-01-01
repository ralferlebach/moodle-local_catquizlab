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
 * User provisioner: turns ground-truth person rows into real Moodle users.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Creates the Moodle users that embody a run's simulated persons (E2.3, part 2).
 *
 * For each person row of a run that has no linked user yet, it creates a real
 * Moodle user via the core user API (requirement 2.6.B), records the id on the
 * person row, and optionally gathers the users into a cohort. It uses only core
 * APIs — no CAT engine and no host activity — so it runs on any Moodle. Course
 * enrolment and the CAT test binding (2.6.C) are a separate step, since they
 * need a course and the adaptivequiz activity. Login credentials are not set
 * here; the worker-login mechanism is a distinct, later decision.
 *
 * Usernames and human names are derived from each person's stored label (from
 * the naming engine), made unique and valid, so the users are traceable back to
 * their ground truth.
 */
class user_provisioner {
    /**
     * Provision Moodle users for the persons of a run.
     *
     * @param int $runid The run whose persons to provision.
     * @param mixed[] $options Optional: 'usernameprefix' (default 'catlab'),
     *                       'emaildomain' (default 'catlab.invalid'),
     *                       'cohortname' (when set, users are added to that system cohort),
     *                       'limit' (at most this many people, 0 for all).
     * @return array{created: int, cohortid: int} How many users were created and the cohort id (0 if none).
     */
    public static function provision(int $runid, array $options = []): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/user/lib.php');

        $prefix = (string) ($options['usernameprefix'] ?? 'catlab');
        $domain = (string) ($options['emaildomain'] ?? simulated_account::DOMAIN);
        $cohortid = self::resolve_cohort($options['cohortname'] ?? null);

        $persons = $DB->get_records_select(
            'local_catquizlab_person',
            'runid = :runid AND moodleuserid IS NULL',
            ['runid' => $runid],
            'id ASC',
            '*',
            0,
            (int) ($options['limit'] ?? 0)
        );

        $created = 0;
        foreach ($persons as $person) {
            // The account and whose it is are one commit: a process that ends between the two would leave an account nobody has,
            // and its person would be given a second one (#219).
            $transaction = $DB->start_delegated_transaction();
            $userid = self::create_user($person, $runid, $prefix, $domain);
            $DB->set_field('local_catquizlab_person', 'moodleuserid', $userid, ['id' => $person->id]);
            if ($cohortid > 0) {
                self::add_to_cohort($cohortid, $userid);
            }
            $transaction->allow_commit();
            $created++;
        }

        return ['created' => $created, 'cohortid' => $cohortid];
    }

    /**
     * Give a simulated person a new account, for a new generation of its sitting (#215).
     *
     * The engine remembers what an account has seen, on the whole site: for ten days by default it weighs down every question
     * the account was shown (lasttimeplayedpenalty). Played with the same account, a new adaptive measurement avoids exactly
     * the questions of the first one, and is another test than the one it stands in for. The person stays who it is — its
     * twin, ability, profile and seeds, from which every answer comes. Only the account is new. The old one keeps its
     * attempts, stays closed and goes with the run (simulated_account::earlier()).
     *
     * @param int $personid The person. An account that is not the lab's own is left as it is.
     * @return int The account the person has now.
     */
    public static function renew(int $personid): int {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/user/lib.php');

        $person = $DB->get_record('local_catquizlab_person', ['id' => $personid], '*', MUST_EXIST);
        $old = (int) $person->moodleuserid;
        $user = $DB->get_record('user', ['id' => $old, 'deleted' => 0], 'id, email, username');
        if (!$user || !simulated_account::is($user) || !str_starts_with($user->username, 'catlab_r' . $person->runid . '_')) {
            return $old;
        }
        $new = self::create_user($person, (int) $person->runid, 'catlab', simulated_account::DOMAIN);
        $DB->set_field('local_catquizlab_person', 'moodleuserid', $new, ['id' => $personid]);
        course_provisioner::enrol_like($old, $new, (int) $DB->get_field('local_catquizlab_run', 'courseid', [
            'id' => $person->runid]));
        $cohorts = $DB->get_fieldset_select('cohort_members', 'cohortid', 'userid = ?', [$old]);
        foreach ($cohorts as $cohortid) {
            self::add_to_cohort((int) $cohortid, $new);
        }

        return $new;
    }

    /**
     * Create one Moodle user for a person row.
     *
     * @param \stdClass $person The person row.
     * @param int $runid The owning run id (used to keep usernames unique across runs).
     * @param string $prefix Username prefix.
     * @param string $domain Email domain.
     * @return int The new user id.
     */
    protected static function create_user(\stdClass $person, int $runid, string $prefix, string $domain): int {
        $label = self::person_label($person);

        $base = clean_param(
            \core_text::strtolower($prefix . '_r' . $runid . '_' . $label),
            PARAM_USERNAME
        );
        $username = self::unique_username($base, $person->id);

        $user = (object) [
            'auth'      => 'manual',
            'confirmed' => 1,
            // Closed, without a password, until its sitting is claimed (simulated_account).
            'suspended' => 1,
            'password'  => AUTH_PASSWORD_NOT_CACHED,
            'mnethostid' => 1,
            'username'  => $username,
            'firstname' => $label,
            // The stratum in words where the language file knows it, its code otherwise.
            'lastname'  => get_string_manager()->string_exists('stratum:' . $person->stratum, 'local_catquizlab')
                ? get_string('stratum:' . $person->stratum, 'local_catquizlab') : ucfirst((string) $person->stratum),
            'email'     => $username . '@' . $domain,
        ];

        $userid = core_compat::create_user($user, false, false);

        return $userid;
    }

    /**
     * Drop the engine's person parameters for one simulated person of a run.
     *
     * Called once a sitting has been read back, so the numbers are already in
     * this plugin's own tables and nothing is lost.
     *
     * Not housekeeping: independence. The engine builds its prior from the
     * abilities already in the context, and once fifty of them are there it
     * takes their standard deviation as that prior. Simulated people all start
     * from the same value, so fifty of them have a standard deviation of zero,
     * and the estimate for the fifty-first divides by it — the "Division by
     * zero" on the live installation, which needed no seeding at all, only
     * enough people. Beyond the crash, person fifty-one being estimated
     * partly from persons one to fifty is a dependency between observations
     * that an experiment must not have: each simulated person sits the test
     * once, alone.
     *
     * @param int $runid The run.
     * @param int $userid The simulated person's account.
     * @return int Rows removed.
     */
    public static function forget_engine_person_params(int $runid, int $userid): int {
        global $DB;

        $usable = $userid > 0
            && environment::engine_available()
            && $DB->get_manager()->table_exists('local_catquiz_personparams');

        if (!$usable) {
            return 0;
        }

        $contextids = $DB->get_fieldset_select(
            'local_catquizlab_scalemap',
            'DISTINCT contextid',
            'runid = :runid AND contextid > 0',
            ['runid' => $runid]
        );
        if ($contextids === []) {
            return 0;
        }

        [$insql, $params] = $DB->get_in_or_equal($contextids, SQL_PARAMS_NAMED, 'ctx');
        $params['userid'] = $userid;
        $select = 'userid = :userid AND contextid ' . $insql;

        $removed = $DB->count_records_select('local_catquiz_personparams', $select, $params);
        if ($removed > 0) {
            $DB->delete_records_select('local_catquiz_personparams', $select, $params);
        }

        return $removed;
    }

    /**
     * The run's contexts, split by whether another run maps them too (#174 AK01, re-audit 03.12.2026 §3.2): a context
     * only this run maps holds only what this run's generations wrote; a shared one also holds other runs' persons.
     *
     * @param int $runid The run.
     * @return array{own: int[], shared: int[]}
     */
    public static function run_contexts(int $runid): array {
        global $DB;

        $contexts = array_map('intval', $DB->get_fieldset_select(
            'local_catquizlab_scalemap',
            'DISTINCT contextid',
            'runid = :runid AND contextid > 0',
            ['runid' => $runid]
        ));
        if ($contexts === []) {
            return ['own' => [], 'shared' => []];
        }
        [$insql, $params] = $DB->get_in_or_equal($contexts, SQL_PARAMS_NAMED, 'ctx');
        $shared = array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT contextid FROM {local_catquizlab_scalemap} WHERE contextid {$insql} AND runid <> :runid",
            $params + ['runid' => $runid]
        ));

        return ['own' => array_values(array_diff($contexts, $shared)), 'shared' => $shared];
    }

    /**
     * Remove person parameters of a run: in contexts only this run maps, every row matching $extra; in shared ones only
     * the rows of this run's own persons' accounts. Never another run's person.
     *
     * @param int $runid The run.
     * @param string $extra An additional condition on the rows ('' for none).
     * @return int Rows removed.
     */
    protected static function remove_run_parameters(int $runid, string $extra): int {
        global $DB;

        if ($runid <= 0 || !environment::engine_available() || !$DB->get_manager()->table_exists('local_catquiz_personparams')) {
            return 0;
        }
        $contexts = self::run_contexts($runid);
        $removed = 0;
        $and = $extra === '' ? '' : " AND ({$extra})";
        if ($contexts['own'] !== []) {
            [$insql, $params] = $DB->get_in_or_equal($contexts['own'], SQL_PARAMS_NAMED, 'own');
            $select = 'contextid ' . $insql . $and;
            $removed += $DB->count_records_select('local_catquiz_personparams', $select, $params);
            $DB->delete_records_select('local_catquiz_personparams', $select, $params);
        }
        if ($contexts['shared'] !== []) {
            $users = array_map('intval', $DB->get_fieldset_select(
                'local_catquizlab_person',
                'DISTINCT moodleuserid',
                'runid = :runid AND moodleuserid > 0',
                ['runid' => $runid]
            ));
            $users = array_merge($users, simulated_account::earlier($runid));
            if ($users !== []) {
                [$insql, $params] = $DB->get_in_or_equal($contexts['shared'], SQL_PARAMS_NAMED, 'sh');
                [$usql, $uparams] = $DB->get_in_or_equal($users, SQL_PARAMS_NAMED, 'u');
                $select = 'contextid ' . $insql . ' AND userid ' . $usql . $and;
                $removed += $DB->count_records_select('local_catquiz_personparams', $select, $params + $uparams);
                $DB->delete_records_select('local_catquiz_personparams', $select, $params + $uparams);
            }
        }

        return $removed;
    }

    /**
     * Clear the engine's person parameters of a run whose sittings are being discarded: a new generation (the run
     * provisioned or provisioned again).
     *
     * Everything this run's generations wrote goes — leaving it is what made every sitting after a reset fail at once:
     * the previous round's fifty identical abilities, whose standard deviation the engine takes as the prior for the
     * next estimate. What is this run's is exactly assigned (#174 AK01): every row of a context only this run maps, and
     * in a context another run maps too only the rows of this run's own persons. Not for a resume of the same
     * generation: that is remove_legacy_seeds().
     *
     * @param int $runid The run.
     * @return int Rows removed.
     */
    public static function remove_seeded_parameters(int $runid): int {
        return self::remove_run_parameters($runid, '');
    }

    /**
     * Remove only the starting abilities an earlier version seeded (status 0, no standard error, no attempt): the
     * resume of the same generation (#174 AK01). They are obsolete by construction — fifty identical 0.0 rows are the
     * "Division by zero" — and nothing continues from them; every row the engine wrote for a sitting that goes on stays.
     *
     * @param int $runid The run.
     * @return int Rows removed.
     */
    public static function remove_legacy_seeds(int $runid): int {
        return self::remove_run_parameters($runid, 'status = 0 AND standarderror IS NULL AND COALESCE(attemptid, 0) = 0');
    }

    /**
     * Write the starting person parameters of a run's simulated users.
     *
     * The engine expects a person to have an ability on every scale of the test
     * before the first question is chosen. In normal use that comes from the
     * activity's own entry path — a peer mean, or the configured fallback. A
     * simulated person is dropped straight into the attempt by the worker, so
     * nothing has established one, and the engine then works with an empty
     * ability set: at the first question it asks for the ability range of
     * `array_key_first($catscales)` on an empty array, the page raises, and no
     * question is ever presented.
     *
     * Seeding 0.0 is the same value the engine's own fallback would use and
     * makes the starting point explicit rather than incidental: every simulated
     * person begins at the scale midpoint, which is what an experiment wants —
     * a person's estimate should be shaped by their answers, not by who
     * happened to sit the test before them.
     *
     * @param int $runid The run whose persons are seeded.
     * @param float $ability The starting ability on every scale.
     * @return int How many parameter rows were written.
     */
    public static function seed_person_parameters(int $runid, float $ability = 0.0): int {
        global $DB;

        if (!environment::engine_available()) {
            return 0;
        }

        $scales = $DB->get_records('local_catquizlab_scalemap', ['runid' => $runid]);
        $persons = $DB->get_records_select(
            'local_catquizlab_person',
            'runid = :runid AND moodleuserid IS NOT NULL',
            ['runid' => $runid]
        );
        if ($scales === [] || $persons === []) {
            return 0;
        }

        // The CAT context of the run, taken from the scales it created.
        $first = reset($scales);
        $contextid = \local_catquiz\catscale::get_context_id((int) $first->catscaleid);

        $now = time();
        $written = 0;
        foreach ($persons as $person) {
            foreach ($scales as $scale) {
                $existing = $DB->get_record('local_catquiz_personparams', [
                    'userid'     => (int) $person->moodleuserid,
                    'catscaleid' => (int) $scale->catscaleid,
                    'contextid'  => $contextid,
                ]);
                if ($existing) {
                    // Never overwrite an ability the engine has since measured:
                    // seeding is a starting point, not a reset.
                    continue;
                }
                $DB->insert_record('local_catquiz_personparams', (object) [
                    'userid'        => (int) $person->moodleuserid,
                    'catscaleid'    => (int) $scale->catscaleid,
                    'contextid'     => $contextid,
                    'ability'       => $ability,
                    'standarderror' => null,
                    'status'        => 0,
                    'timecreated'   => $now,
                    'timemodified'  => $now,
                ]);
                $written++;
            }
        }

        return $written;
    }

    /**
     * Resolve the human-readable label of a person from its profile, or a fallback.
     *
     * @param \stdClass $person The person row.
     * @return string
     */
    protected static function person_label(\stdClass $person): string {
        $profile = json_decode((string) $person->profilejson, true);
        if (is_array($profile) && !empty($profile['label'])) {
            return (string) $profile['label'];
        }
        return 'person-' . $person->id;
    }

    /**
     * Make a username unique by appending the person id when needed.
     *
     * @param string $base The cleaned base username.
     * @param int $personid The person id, used as a stable disambiguator.
     * @return string A username not currently present in the user table.
     */
    protected static function unique_username(string $base, int $personid): string {
        global $DB;

        if ($base === '') {
            $base = 'catlab_person';
        }
        $base = \core_text::substr($base, 0, 80);
        $username = $base;
        // Taken by another person of the run with the same label, or by this one's account before (renew()).
        for ($i = 1; $DB->record_exists('user', ['username' => $username, 'mnethostid' => 1]); $i++) {
            $username = $base . '_' . $personid . ($i > 1 ? '_' . $i : '');
        }
        return $username;
    }

    /**
     * Resolve (creating if necessary) a system cohort by name.
     *
     * @param string|null $cohortname The cohort name, or null to skip cohorts.
     * @return int The cohort id, or 0 when no cohort was requested.
     */
    protected static function resolve_cohort(?string $cohortname): int {
        global $DB, $CFG;

        if ($cohortname === null || trim($cohortname) === '') {
            return 0;
        }
        require_once($CFG->dirroot . '/cohort/lib.php');

        $systemcontext = \context_system::instance();
        $existing = $DB->get_record('cohort', [
            'contextid' => $systemcontext->id,
            'name'      => $cohortname,
        ]);
        if ($existing) {
            return (int) $existing->id;
        }

        return (int) cohort_add_cohort((object) [
            'contextid'   => $systemcontext->id,
            'name'        => $cohortname,
            'idnumber'    => '',
            'description' => '',
        ]);
    }

    /**
     * Add a user to a cohort unless already a member.
     *
     * @param int $cohortid The cohort id.
     * @param int $userid The user id.
     * @return void
     */
    protected static function add_to_cohort(int $cohortid, int $userid): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/cohort/lib.php');

        if (!$DB->record_exists('cohort_members', ['cohortid' => $cohortid, 'userid' => $userid])) {
            cohort_add_member($cohortid, $userid);
        }
    }
}
