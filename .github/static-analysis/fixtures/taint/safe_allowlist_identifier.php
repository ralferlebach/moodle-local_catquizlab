<?php
// Fixture (#190 DoD01), never part of the plugin: a sort column chosen from an allowlist.
// Expected: no finding
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
require(__DIR__ . '/../../../../config.php');
$requested = optional_param('sort', '', PARAM_RAW);
$sort = match ($requested) {
    'name' => 'username ASC',
    default => 'id ASC',
};
$rows = $DB->get_records('user', [], $sort);
