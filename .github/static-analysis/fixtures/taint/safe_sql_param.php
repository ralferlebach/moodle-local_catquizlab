<?php
// Fixture (#190 DoD01), never part of the plugin: the request value as a bound parameter.
// Expected: no finding
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
require(__DIR__ . '/../../../../config.php');
$name = optional_param('name', '', PARAM_RAW);
$rows = $DB->get_records_sql('SELECT id FROM {user} WHERE username = ?', [$name]);
$rows = $DB->get_records_select('user', 'username = :name', ['name' => $name]);
