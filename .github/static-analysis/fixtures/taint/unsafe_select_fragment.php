<?php
// Fixture (#190 DoD01), never part of the plugin: a PARAM_TEXT request value interpolated into a _select fragment.
// Expected: TaintedSql
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
require(__DIR__ . '/../../../../config.php');
$name = required_param('name', PARAM_TEXT);
$count = $DB->count_records_select('user', "username = '$name'");
