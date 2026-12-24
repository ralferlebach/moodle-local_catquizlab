<?php
// Fixture (#190 DoD01), never part of the plugin: a request URL as the redirect target.
// Expected: TaintedHeader
require(__DIR__ . '/../../../../config.php');
$url = optional_param('next', '', PARAM_RAW);
redirect($url);
