<?php
// Fixture (#190 DoD01), never part of the plugin: a request value concatenated into SQL via variables.
// Expected: moodle-sql-from-request
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
$name = optional_param('name', '', PARAM_TEXT);
$where = "username = '" . $name . "'";
$rows = $DB->get_records_sql('SELECT id FROM {user} WHERE ' . $where);
