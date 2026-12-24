<?php
// Fixture (#190 DoD01), never part of the plugin: a sort column chosen from an allowlist.
// Expected: no finding
require(__DIR__ . '/../../../../config.php');
$requested = optional_param('sort', '', PARAM_RAW);
$sort = match ($requested) {
    'name' => 'username ASC',
    default => 'id ASC',
};
$rows = $DB->get_records('user', [], $sort);
