<?php
// Fixture (#190 DoD01): a PARAM_RAW value interpolated into a _select fragment.
// Expected: moodle-sql-from-request
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
$name = required_param('name', PARAM_RAW);
$n = $DB->count_records_select('user', "username = '$name'");
