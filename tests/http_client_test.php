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

use local_catquizlab\local\http_client;
use local_catquizlab\local\hub_client;
use local_catquizlab\local\worker_target;

/**
 * A key is sent to nobody whose certificate does not prove who they are (#223).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\http_client
 * @covers     \local_catquizlab\local\hub_client
 * @covers     \local_catquizlab\local\worker_target
 */
final class http_client_test extends \advanced_testcase {
    /** @var resource|null The server. */
    protected $server = null;

    /** @var string Its directory: cert.pem, key.pem and log, a line for each request that arrived. */
    protected string $dir = '';

    /** @var string Its address. */
    protected string $url = '';

    /**
     * A server over TLS on this machine, with a certificate for it that it signed itself.
     *
     * @return void
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        $this->dir = make_request_directory();
        $conf = "[req]\ndistinguished_name=dn\nx509_extensions=ext\n[dn]\n[ext]\nsubjectAltName=IP:127.0.0.1\n"
            . "basicConstraints=critical,CA:TRUE\n";
        file_put_contents($this->dir . '/openssl.cnf', $conf);
        $with = ['config' => $this->dir . '/openssl.cnf', 'x509_extensions' => 'ext', 'digest_alg' => 'sha256',
            'private_key_bits' => 2048];
        $key = openssl_pkey_new($with);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => '127.0.0.1'], $key, $with), null, $key, 2, $with);
        openssl_x509_export_to_file($cert, $this->dir . '/cert.pem');
        openssl_pkey_export_to_file($key, $this->dir . '/key.pem', null, $with);
        file_put_contents($this->dir . '/log', '');
        file_put_contents($this->dir . '/server.php', '<?php $s = stream_socket_server("tcp://127.0.0.1:0");
            file_put_contents(__DIR__ . "/port", substr(strrchr(stream_socket_get_name($s, false), ":"), 1));
            while (true) {
                $c = @stream_socket_accept($s, 60);
                if (!$c) { exit; }
                stream_context_set_option($c, "ssl", "local_cert", __DIR__ . "/cert.pem");
                stream_context_set_option($c, "ssl", "local_pk", __DIR__ . "/key.pem");
                if (@stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
                    file_put_contents(__DIR__ . "/log", strtok((string) fgets($c), "\n") . "\n", FILE_APPEND);
                    fwrite($c, "HTTP/1.1 200 OK\r\nConnection: close\r\nContent-Length: 11\r\n\r\n{\"ok\":true}");
                }
                fclose($c);
            }');
        $null = ['file', '/dev/null', 'w'];
        $this->server = proc_open([PHP_BINARY, $this->dir . '/server.php'], [1 => $null, 2 => $null], $pipes) ?: null;
        for ($i = 0; $i < 100 && !is_file($this->dir . '/port'); $i++) {
            usleep(50000);
        }
        $this->url = 'https://127.0.0.1:' . file_get_contents($this->dir . '/port');
        set_config('curlsecurityblockedhosts', '');
        set_config('curlsecurityallowedport', '');
        $CFG->local_catquizlab_worker_origins = [$this->url];
        set_config('worker_base_url', $this->url, 'local_catquizlab');
    }

    protected function tearDown(): void {
        global $CFG;
        if ($this->server) {
            proc_terminate($this->server, 9);
            proc_close($this->server);
        }
        @unlink($CFG->dataroot . '/moodleorgca.crt');
        parent::tearDown();
    }

    /**
     * The three ways a request leaves with something in it.
     *
     * @return void
     */
    public function test_nothing_is_sent_to_a_receiver_nobody_vouches_for(): void {
        global $CFG;

        $hub = new \ReflectionMethod(hub_client::class, 'call');
        $ways = [
            'client' => fn() => http_client::make()->post($this->url . '/', 'wstoken=secret'),
            'worker' => fn() => worker_target::client()->post($this->url . '/', 'wstoken=secret'),
            'hub' => fn() => json_encode($hub->invoke(null, $this->url, 'secret', 'local_catquizlab_hub_fetch_results', [])),
        ];
        foreach ($ways as $name => $send) {
            try {
                $answer = $send();
            } catch (\moodle_exception $e) {
                $answer = $e->errorcode;
            }
            $this->assertStringNotContainsString('"ok"', (string) $answer, $name);
        }
        $this->assertSame('', file_get_contents($this->dir . '/log'), 'no request arrived');

        // The same certificate, entered where Moodle looks for authorities: all three arrive.
        copy($this->dir . '/cert.pem', $CFG->dataroot . '/moodleorgca.crt');
        foreach ($ways as $name => $send) {
            $this->assertStringContainsString('"ok":true', (string) $send(), $name);
        }
        $this->assertSame(3, substr_count((string) file_get_contents($this->dir . '/log'), 'POST /'));
    }
}
