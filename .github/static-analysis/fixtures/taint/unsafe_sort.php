<?php
// Fixture (#190 DoD01), never part of the plugin: a request value as the sort of get_records.
// Expected: TaintedSql
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
require(__DIR__ . '/../../../../config.php');
$sort = optional_param('sort', 'id', PARAM_RAW);
$rows = $DB->get_records('user', [], $sort);
