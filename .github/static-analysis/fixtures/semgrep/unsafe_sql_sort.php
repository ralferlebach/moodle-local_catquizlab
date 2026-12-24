<?php
// Fixture (#190 DoD01): a request value as the sort of get_records.
// Expected: moodle-sql-from-request
$sort = optional_param('sort', 'id', PARAM_RAW);
$rows = $DB->get_records('user', [], $sort);
