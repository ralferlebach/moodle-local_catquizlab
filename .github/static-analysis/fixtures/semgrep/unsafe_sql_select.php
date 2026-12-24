<?php
// Fixture (#190 DoD01): a PARAM_RAW value interpolated into a _select fragment.
// Expected: moodle-sql-from-request
$name = required_param('name', PARAM_RAW);
$n = $DB->count_records_select('user', "username = '$name'");
