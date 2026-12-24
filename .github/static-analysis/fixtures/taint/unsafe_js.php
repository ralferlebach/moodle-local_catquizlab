<?php
// Fixture (#190 DoD01), never part of the plugin: a request value as inline JavaScript.
// Expected: TaintedHtml
require(__DIR__ . '/../../../../config.php');
$code = optional_param('code', '', PARAM_RAW);
$PAGE->requires->js_init_code('var x = "' . $code . '";');
