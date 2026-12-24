<?php
// Fixture (#190 DoD01), never part of the plugin: a request value concatenated into SQL via variables.
// Expected: moodle-sql-from-request
$name = optional_param('name', '', PARAM_TEXT);
$where = "username = '" . $name . "'";
$rows = $DB->get_records_sql('SELECT id FROM {user} WHERE ' . $where);
