<?php
// Fixture (#223): the plugin's own client checks it.
// Expected: no finding
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
$curl = \local_catquizlab\local\http_client::make();
$curl->post('https://hub.example/webservice/rest/server.php', ['wstoken' => $token]);
