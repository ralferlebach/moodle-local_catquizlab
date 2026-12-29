<?php
// Fixture (#190 DoD01), never part of the plugin: a request URL as the redirect target.
// Expected: TaintedHeader
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
require(__DIR__ . '/../../../../config.php');
$url = optional_param('next', '', PARAM_RAW);
redirect($url);
