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

namespace local_catquizlab;

use local_catquizlab\external\job_claim;
use local_catquizlab\external\job_complete;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\simulated_account;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\simulated_account::class)]
/**
 * The accounts of simulated people: nobody signs in with them but the execution that holds the sitting.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\simulated_account
 */
final class simulated_account_test extends \advanced_testcase {
    /**
     * A run with one queued sitting of a provisioned person.
     *
     * @return array{run: \stdClass, userid: int, attemptid: int}
     */
    protected function sitting(): array {
        global $DB;

        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run(['status' => \local_catquizlab\local\registry::STATUS_READY]);
        $personid = (int) $DB->insert_record('local_catquizlab_person', (object) ['runid' => $run->id,
            'stratum' => 'conforming', 'severity' => 'none', 'abilityglobal' => 0.0, 'moodleuserid' => null,
            'profilejson' => json_encode(['global' => 0.0, 'categories' => []]), 'timecreated' => 1, 'timemodified' => 1]);
        \local_catquizlab\local\user_provisioner::provision((int) $run->id);
        $userid = (int) $DB->get_field('local_catquizlab_person', 'moodleuserid', ['id' => $personid]);
        $attemptid = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id,
            'personid' => $personid, 'status' => attempt_scheduler::STATUS_QUEUED, 'nextruntime' => 0, 'tries' => 0,
            'timecreated' => 1, 'timemodified' => 1]);

        return ['run' => $run, 'userid' => $userid, 'attemptid' => $attemptid];
    }

    /**
     * Whether Moodle lets somebody sign in.
     *
     * @param int $userid The account.
     * @param string $password The password tried.
     * @return bool
     */
    protected function signs_in(int $userid, string $password): bool {
        global $DB;

        // Moodle writes every refused sign-in to the server's log, with the browser it came from.
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $log = ini_set('error_log', '/dev/null');
        try {
            return (bool) authenticate_user_login($DB->get_field('user', 'username', ['id' => $userid]), $password);
        } finally {
            ini_set('error_log', (string) $log);
        }
    }

    /**
     * Closed before the claim, open for its execution alone, closed after its report.
     *
     * @return void
     */
    public function test_an_account_is_open_for_the_execution_that_holds_the_sitting(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $s = $this->sitting();
        // An old installation's suffix changes nothing any more.
        set_config('worker_login_suffix', '!x', 'local_catquizlab');
        foreach (['', (string) $s['userid'], $s['userid'] . '!x', AUTH_PASSWORD_NOT_CACHED] as $guess) {
            $this->assertFalse($this->signs_in($s['userid'], $guess), "\"$guess\" opens the account before its claim");
        }

        worker_registry::acquire_slot(1, 'w1');
        $job = job_claim::clean_returnvalue(job_claim::execute_returns(), job_claim::execute(
            'w1',
            job_claim::WORKER_CONTRACT,
            worker_registry::generation_of('w1')
        ));
        $this->assertTrue($job['hasjob'], $job['message']);
        $this->assertSame(32, strlen($job['password']));
        $this->assertTrue($this->signs_in($s['userid'], $job['password']));
        $this->assertFalse($this->signs_in($s['userid'], (string) $s['userid']));
        // In play: neither the maintenance nor a stray report of another execution closes it.
        $this->assertSame(0, simulated_account::sweep());
        $this->assertFalse(simulated_account::close($s['userid']));

        job_complete::execute(
            $s['attemptid'],
            'failed',
            1,
            0,
            'a test',
            '',
            'w1',
            '',
            (int) $job['executionid'],
            worker_registry::generation_of('w1')
        );
        $this->assertNotSame(
            attempt_scheduler::STATUS_RUNNING,
            (int) $DB->get_field('local_catquizlab_attempt', 'status', ['id' => $s['attemptid']])
        );
        $this->assertSame(1, (int) $DB->get_field('user', 'suspended', ['id' => $s['userid']]));
        $this->assertFalse($this->signs_in($s['userid'], $job['password']));
    }

    /**
     * What a dead worker left open is closed by the scheduled task, also while the suite is off; a person's account is
     * never touched.
     *
     * @return void
     */
    public function test_the_maintenance_closes_what_nobody_plays(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $s = $this->sitting();
        $person = $this->getDataGenerator()->create_user(['password' => 'Pers0n!pw', 'email' => 'someone@example.com']);
        $password = simulated_account::open($s['userid']);
        $this->assertTrue($this->signs_in($s['userid'], $password));
        $this->assertSame(1, simulated_account::idle());
        $this->assertSame('', simulated_account::open((int) $person->id), 'a person gets no new password');

        set_config('enabled', 0, 'local_catquizlab');
        ob_start();
        (new \local_catquizlab\task\pipeline_tick())->execute();
        ob_end_clean();
        $this->assertSame(0, simulated_account::idle());
        $this->assertFalse($this->signs_in($s['userid'], $password));
        $this->assertFalse(simulated_account::close((int) $person->id));
        $this->assertTrue($this->signs_in((int) $person->id, 'Pers0n!pw'));
        $this->assertSame(0, (int) $DB->get_field('user', 'suspended', ['id' => $person->id]));
    }

    /**
     * The upgrade closes the accounts of earlier builds, and leaves one in play and a person's alone.
     *
     * @return void
     */
    public function test_the_upgrade_closes_the_accounts_of_earlier_builds(): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/local/catquizlab/db/upgrade.php');
        $this->resetAfterTest();
        $idle = $this->sitting();
        $played = $this->sitting();
        $person = $this->getDataGenerator()->create_user(['password' => 'Pers0n!pw']);
        foreach ([$idle, $played] as $s) {
            // As a build before made them: open, the id as the password.
            $DB->set_field('user', 'suspended', 0, ['id' => $s['userid']]);
            update_internal_user_password($DB->get_record('user', ['id' => $s['userid']]), (string) $s['userid']);
            $this->assertTrue($this->signs_in($s['userid'], (string) $s['userid']));
        }
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_RUNNING, ['id' => $played['attemptid']]);

        local_catquizlab_upgrade_close_simulated_accounts();

        $this->assertFalse($this->signs_in($idle['userid'], (string) $idle['userid']));
        $this->assertTrue($this->signs_in($played['userid'], (string) $played['userid']), 'a sitting in play goes on');
        $this->assertTrue($this->signs_in((int) $person->id, 'Pers0n!pw'));
        // It ends, and then nobody signs in with it either.
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_COLLECTED, ['id' => $played['attemptid']]);
        simulated_account::sweep();
        $this->assertFalse($this->signs_in($played['userid'], (string) $played['userid']));
    }

    /**
     * After the plugin is gone, no account of its own can sign in, and nobody else's changed.
     *
     * @return void
     */
    public function test_uninstalling_leaves_no_account_open(): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/local/catquizlab/db/uninstall.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $s = $this->sitting();
        $password = simulated_account::open($s['userid']);
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_RUNNING, ['id' => $s['attemptid']]);
        \local_catquizlab\local\worker_access::ensure();
        $person = $this->getDataGenerator()->create_user(['password' => 'Pers0n!pw']);
        $file = $CFG->dataroot . '/local_catquizlab/worker-logs/a.log';
        make_writable_directory(dirname($file));
        file_put_contents($file, 'x');

        $this->assertTrue(xmldb_local_catquizlab_uninstall());

        $this->assertFalse($this->signs_in($s['userid'], $password));
        $this->assertFalse($DB->record_exists('role', ['shortname' => \local_catquizlab\local\worker_access::ROLE]));
        $this->assertFalse($DB->record_exists('user', [
            'username' => \local_catquizlab\local\worker_access::USERNAME, 'deleted' => 0]));
        $this->assertSame(0, $DB->count_records('external_tokens'));
        $this->assertFileDoesNotExist($file);
        $this->assertTrue($this->signs_in((int) $person->id, 'Pers0n!pw'));
    }
}
