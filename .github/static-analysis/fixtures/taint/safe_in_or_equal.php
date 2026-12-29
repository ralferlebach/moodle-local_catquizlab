<?php
// Fixture (#190 DoD01), never part of the plugin: request values through get_in_or_equal and sql_like with a placeholder.
// Expected: no finding
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
require(__DIR__ . '/../../../../config.php');
$ids = optional_param_array('ids', [], PARAM_RAW);
[$insql, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
$rows = $DB->get_records_select('user', "id $insql", $inparams);
$like = $DB->sql_like('username', ':pattern');
$rows = $DB->get_records_select('user', $like, ['pattern' => optional_param('q', '', PARAM_RAW)]);
