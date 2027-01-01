<?php
// Fixture (#190 DoD01), never part of the plugin: a request value as inline JavaScript.
// Expected: TaintedHtml
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
require(__DIR__ . '/../../../../config.php');
$code = optional_param('code', '', PARAM_RAW);
$PAGE->requires->js_init_code('var x = "' . $code . '";');
