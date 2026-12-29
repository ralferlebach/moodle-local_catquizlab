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

use local_catquizlab\admin\checked_setting;
use local_catquizlab\form\settings_form;
use local_catquizlab\local\selftest;
use local_catquizlab\local\setting_limits;
use local_catquizlab\local\worker_access;
use local_catquizlab\local\worker_launcher;
use local_catquizlab\local\worker_runtime;
use local_catquizlab\local\worker_target;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\worker_target::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\setting_limits::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\worker_access::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\selftest::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\admin\checked_setting::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\form\settings_form::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\event\setup_changed::class)]
/**
 * What of the site a person may change through the suite, what its settings may be, and where the service key goes.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\worker_target
 * @covers     \local_catquizlab\local\setting_limits
 * @covers     \local_catquizlab\local\worker_access
 * @covers     \local_catquizlab\local\selftest
 * @covers     \local_catquizlab\admin\checked_setting
 * @covers     \local_catquizlab\form\settings_form
 * @covers     \local_catquizlab\event\setup_changed
 */
final class site_authority_test extends \advanced_testcase {
    /** @var resource[] Servers started by a test. */
    protected array $servers = [];

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    protected function tearDown(): void {
        foreach ($this->servers as $server) {
            proc_terminate($server, 9);
            proc_close($server);
        }
        $this->servers = [];
        parent::tearDown();
    }

    /**
     * Somebody who runs experiments and may not configure the site.
     *
     * @return \stdClass
     */
    protected function operator(): \stdClass {
        $user = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        $context = \context_system::instance();
        foreach (['view', 'execute', 'export', 'purge'] as $right) {
            assign_capability('local/catquizlab:' . $right, CAP_ALLOW, $role, $context->id, true);
        }
        role_assign($role, $user->id, $context->id);

        return $user;
    }

    /**
     * A web server of one script on this machine.
     *
     * @param string $script What it answers; $log is the file it may write to.
     * @return array{0: string, 1: string} Its address and its log.
     */
    protected function serve(string $script): array {
        $dir = make_request_directory();
        $log = $dir . '/log';
        file_put_contents($log, '');
        file_put_contents($dir . '/index.php', '<?php $log = ' . var_export($log, true) . '; ' . $script);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $null = ['file', '/dev/null', 'w'];
        $server = proc_open([PHP_BINARY, '-n', '-S', "127.0.0.1:$port", $dir . '/index.php'], [1 => $null, 2 => $null], $pipes);
        $this->servers[] = $server;
        for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(50000);
        }

        return ["http://127.0.0.1:$port", $log];
    }

    /**
     * Addresses and whether the service key may go there.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function addresses(): array {
        return [
            'the site' => ['https://www.example.com/moodle', true],
            'the site, with a slash' => ['https://www.example.com/moodle/', true],
            'the site, in capitals' => ['HTTPS://WWW.EXAMPLE.COM/moodle', true],
            'the site, with its port' => ['https://www.example.com:443/moodle', true],
            'this machine' => ['http://127.0.0.1:8080', true],
            'this machine, by name' => ['http://localhost', true],
            'this machine, IPv6' => ['http://[::1]:8000', true],
            'named by the server' => ['http://moodle-web:8080/moodle', true],
            'the site without encryption' => ['http://www.example.com/moodle', false],
            'another port' => ['https://www.example.com:8443/moodle', false],
            'another path of the host' => ['https://www.example.com/other', false],
            'another host' => ['https://evil.example/moodle', false],
            'a host that begins like it' => ['https://www.example.com.evil.example/moodle', false],
            'the site as a user name' => ['https://www.example.com@evil.example/moodle', false],
            'a host that begins like this machine' => ['http://127.0.0.1.evil.example', false],
            'localhost of somebody' => ['http://localhost.evil.example', false],
            'the cloud\'s own address' => ['http://169.254.169.254/latest', false],
            'an inner address' => ['http://10.0.0.5/moodle', false],
            'a named host on another port' => ['http://moodle-web:9999/moodle', false],
            'a file' => ['file:///etc/passwd', false],
            'another protocol' => ['gopher://127.0.0.1:25', false],
            'with parameters' => ['https://www.example.com/moodle?x=1', false],
            'with a backslash' => ['https://www.example.com\@evil.example/moodle', false],
            'with a line break' => ["https://www.example.com/moodle\n.evil.example", false],
            'no address' => ['moodle', false],
        ];
    }

    /**
     * The one rule, and that everybody who stores or uses the address follows it.
     *
     * @dataProvider addresses
     * @param string $url The address.
     * @param bool $may Whether it may be used.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('addresses')]
    public function test_where_the_key_may_go(string $url, bool $may): void {
        global $CFG;

        $this->setAdminUser();
        $CFG->local_catquizlab_worker_origins = ['http://moodle-web:8080'];
        $this->assertSame($may, worker_target::refusal($url) === null);
        $setting = new checked_setting('local_catquizlab/worker_base_url', 'x', 'x', '', PARAM_RAW_TRIMMED);
        $this->assertSame($may, $setting->validate($url) === true);
        $form = new settings_form(new \moodle_url('/'));
        $errors = $form->validation(['worker_base_url' => $url], []);
        $this->assertSame($may, !isset($errors['worker_base_url']));
        set_config('worker_base_url', $url, 'local_catquizlab');
        $this->assertSame($may, worker_target::trusted());
        $missing = worker_launcher::missing(worker_launcher::config_from_settings());
        $this->assertSame($may, !in_array('worker_base_url', $missing, true));
        if (!$may) {
            // Stored by an older version or another way: nothing leaves, and no worker is started with it.
            set_config('worker_token', 'secret-of-the-site', 'local_catquizlab');
            $check = array_column(selftest::run()['checks'], null, 'id')['webservice'];
            $this->assertFalse($check['ok']);
            $this->assertSame(worker_target::refusal(worker_target::url()), $check['detail']);
            $this->expectException(\moodle_exception::class);
            worker_target::client();
        }
    }

    /**
     * An empty address is the site's own.
     *
     * @return void
     */
    public function test_without_an_address(): void {
        global $CFG;

        set_config('worker_base_url', '', 'local_catquizlab');
        $this->assertSame($CFG->wwwroot, worker_target::url());
        $this->assertTrue(worker_target::trusted());
        $setting = new checked_setting('local_catquizlab/worker_base_url', 'x', 'x', '', PARAM_RAW_TRIMMED);
        $this->assertTrue($setting->validate(' '));
    }

    /**
     * The check sends the key to the address it was allowed for, and no redirect takes it on.
     *
     * @return void
     */
    public function test_a_redirect_does_not_take_the_key_along(): void {
        $this->setAdminUser();
        set_config('worker_token', 'secret-of-the-site', 'local_catquizlab');
        $check = static fn(): array => array_column(selftest::run()['checks'], null, 'id')['webservice'];

        [$good, $log] = $this->serve('file_put_contents($log, json_encode($_POST), FILE_APPEND);
            header("Content-Type: application/json"); echo json_encode(["found" => false]);');
        set_config('worker_base_url', $good, 'local_catquizlab');
        $this->assertTrue($check()['ok']);
        $this->assertStringContainsString('secret-of-the-site', file_get_contents($log), 'it did reach the server');

        [$foreign, $heard] = $this->serve('file_put_contents($log, $_SERVER["REQUEST_METHOD"] . json_encode($_REQUEST) . "\n",
            FILE_APPEND); echo json_encode(["found" => false]);');
        foreach ([301, 302, 303, 307, 308] as $status) {
            [$redirects] = $this->serve("header('Location: $foreign/webservice/rest/server.php', true, $status);");
            set_config('worker_base_url', $redirects, 'local_catquizlab');
            $this->assertFalse($check()['ok'], (string) $status);
        }
        $this->assertSame('', file_get_contents($heard), 'nobody else heard of it');
    }

    /**
     * Whoever runs experiments does not set up the site: refused before anything is changed, asked or started.
     *
     * @return void
     */
    public function test_an_operator_changes_nothing_of_the_site(): void {
        global $DB;

        $this->preventResetByRollback();
        $this->setUser($this->operator());
        $tables = ['config', 'config_plugins', 'external_services', 'external_services_users', 'external_tokens', 'role',
            'role_capabilities', 'role_assignments', 'user', 'task_adhoc'];
        $state = static function () use ($DB, $tables): array {
            $out = [];
            foreach ($tables as $table) {
                $out[$table] = md5(json_encode($DB->get_records($table, null, 'id')));
            }
            return $out;
        };
        $before = $state();
        $sink = $this->redirectEvents();
        $calls = [
            [worker_access::class, 'ensure'], [worker_runtime::class, 'ensure'],
            [\local_catquizlab\local\setup_wizard::class, 'run'], [\local_catquizlab\local\setup_wizard::class, 'enable_pipeline'],
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail(implode('::', $call) . ' did not refuse');
            } catch (\required_capability_exception $e) {
                $this->assertStringContainsString(get_capability_string('moodle/site:config'), $e->getMessage());
            }
        }
        $this->assertSame($before, $state());
        $this->assertSame([], $sink->get_events());
        $this->assertNotContains('worker_node_path', settings_form::saved_fields());
        $this->assertNotContains('worker_base_url', settings_form::saved_fields());
        $this->assertContains('worker_concurrency', settings_form::saved_fields(), 'what is theirs stays theirs');
    }

    /**
     * An administrator sets it up; the site's log says what changed, once, and not the key.
     *
     * @return void
     */
    public function test_an_administrator_sets_it_up_and_the_log_says_so(): void {
        global $DB, $CFG;

        $this->setAdminUser();
        // What a site that never had a web service looks like.
        set_config('enablewebservices', 0);
        set_config('webserviceprotocols', '');
        $sink = $this->redirectEvents();
        $done = worker_access::ensure();
        $this->assertTrue($done['ok']);
        $this->assertContains('webservices', $done['changed']);
        $token = (string) get_config('local_catquizlab', 'worker_token');
        $this->assertNotSame('', $token);
        $setup = array_values(array_filter(
            $sink->get_events(),
            static fn($event): bool => $event instanceof \local_catquizlab\event\setup_changed
        ));
        $this->assertCount(1, $setup);
        $this->assertSame(array_values(array_unique($done['changed'])), $setup[0]->other['changed']);
        $this->assertStringContainsString('webservices', $setup[0]->get_description());
        $this->assertNotSame('', $setup[0]->get_name());
        $this->assertStringNotContainsString($token, json_encode($setup[0]->get_data()));
        $logged = $DB->get_records('config_log', ['name' => 'enablewebservices'], 'id DESC', 'id, oldvalue, value', 0, 1);
        $this->assertSame(['0', '1'], [reset($logged)->oldvalue, reset($logged)->value]);
        $sink->clear();
        $this->assertSame([], worker_access::ensure()['changed'], 'nothing left to do');
        $this->assertSame([], $sink->get_events(), 'and nothing said');
        // Programs are not set over the web where the server says so, not even by an administrator.
        $this->assertContains('worker_node_path', settings_form::saved_fields());
        $CFG->preventexecpath = true;
        $this->assertNotContains('worker_node_path', settings_form::saved_fields());
    }

    /**
     * Every numeric setting: its limits on both entries, with the same answer, and nothing moved into range in silence.
     *
     * @return void
     */
    public function test_numeric_settings_have_one_answer(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');

        $this->setAdminUser();
        $page = admin_get_root(true, true)->locate(\local_catquizlab\local\registry::SETTINGS_SECTION);
        $settings = [];
        foreach ($page->settings as $setting) {
            if ($setting->plugin === 'local_catquizlab' && $setting instanceof checked_setting) {
                $settings[$setting->name] = $setting;
            }
        }
        $this->assertSame([], array_diff_key(setting_limits::LIMITS, $settings), 'each of them is checked on Moodle\'s page');
        $form = new settings_form(new \moodle_url('/'));
        foreach (setting_limits::LIMITS as $name => [$lowest, $highest, $empty]) {
            $setting = $settings[$name];
            $default = $setting->get_defaultsetting();
            $this->assertTrue($setting->validate($default), "$name: its own default");
            set_config($name, $default, 'local_catquizlab');
            $good = [$lowest, $highest, $highest - 1];
            $bad = [$lowest - 1, 'abc', '5.7', '1e3', '0x10', '007', '1 000', '--1', $empty ? '-1' : ''];
            if ($highest < setting_limits::UNBOUNDED) {
                $bad[] = $highest + 1;
            }
            if ($empty) {
                $good[] = '';
                $good[] = '0';
            } else if ($lowest > 0) {
                $bad[] = '0';
            }
            foreach ($good as $value) {
                $this->assertTrue($setting->validate((string) $value), "$name = $value");
                $this->assertArrayNotHasKey($name, $form->validation([$name => (string) $value], []), "$name = $value");
                $this->assertSame('', $setting->write_setting((string) $value));
            }
            $kept = get_config('local_catquizlab', $name);
            foreach ($bad as $value) {
                $said = $setting->validate((string) $value);
                $this->assertIsString($said, "$name = '$value'");
                $this->assertSame($said, $form->validation([$name => (string) $value], [])[$name], 'the same words');
                $this->assertSame($said, $setting->write_setting((string) $value));
                $this->assertSame($kept, get_config('local_catquizlab', $name), 'not stored, not changed');
            }
        }
        $profile = $settings['dbreadiness_profile'];
        foreach (['', '8/16/4', '8.5/-/4', '//'] as $value) {
            $this->assertTrue($profile->validate($value), $value);
        }
        foreach (['8', '8/16', 'a/b/c', '-1/2/3'] as $value) {
            $this->assertIsString($profile->validate($value), $value);
        }
    }

    /**
     * Every cache the plugin defines has its name in both languages.
     *
     * @return void
     */
    public function test_cache_names(): void {
        $definitions = [];
        require(__DIR__ . '/../db/caches.php');
        $this->assertNotEmpty($definitions);
        foreach (['en', 'de'] as $lang) {
            $string = [];
            require(__DIR__ . "/../lang/$lang/local_catquizlab.php");
            foreach (array_keys($definitions) as $name) {
                $this->assertArrayHasKey('cachedef_' . $name, $string, $lang);
            }
        }
    }
}
