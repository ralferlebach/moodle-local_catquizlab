<?php
// Fixture (#190 DoD01), never part of the plugin: a request value concatenated into SQL through intermediate variables.
// Expected: TaintedSql
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
require(__DIR__ . '/../../../../config.php');
$name = optional_param('name', '', PARAM_RAW);
$where = "username = '" . $name . "'";
$sql = 'SELECT id FROM {user} WHERE ' . $where;
$rows = $DB->get_records_sql($sql);
