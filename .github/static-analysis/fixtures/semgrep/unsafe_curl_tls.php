<?php
// Fixture (#223): a request whose receiver's certificate nobody checks.
// Expected: moodle-curl-unverified-tls
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
$curl = new \curl();
$curl->post('https://hub.example/webservice/rest/server.php', ['wstoken' => $token]);
