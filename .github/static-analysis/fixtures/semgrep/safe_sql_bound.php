<?php
// Fixture (#190 DoD01): bound parameters, get_in_or_equal, a PARAM_INT value, an allowlisted sort.
// Expected: no finding
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
$name = optional_param('name', '', PARAM_RAW);
$rows = $DB->get_records_sql('SELECT id FROM {user} WHERE username = ?', [$name]);
$ids = optional_param_array('ids', [], PARAM_INT);
[$insql, $params] = $DB->get_in_or_equal($ids);
$rows = $DB->get_records_select('user', "id $insql", $params);
$id = optional_param('id', 0, PARAM_INT);
$rows = $DB->get_records_sql("SELECT id FROM {user} WHERE id = $id");
$requested = optional_param('sort', '', PARAM_RAW);
$sort = $requested === 'name' ? 'username' : 'id';
$rows = $DB->get_records('user', [], $sort);
