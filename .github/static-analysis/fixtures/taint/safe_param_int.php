<?php
// Fixture (#190 DoD01), never part of the plugin: PARAM_INT and PARAM_ALPHANUMEXT values in HTML and SQL.
// Expected: no finding
require(__DIR__ . '/../../../../config.php');
$id = optional_param('id', 0, PARAM_INT);
$key = required_param('key', PARAM_ALPHANUMEXT);
echo '<p>' . $id . ' ' . $key . '</p>';
$rows = $DB->get_records_sql("SELECT id FROM {user} WHERE id = $id");
