<?php
// Fixture (#190 DoD01): a PARAM_NOTAGS value echoed.
// Expected: moodle-html-from-request
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
$text = optional_param('text', '', PARAM_NOTAGS);
echo '<p>' . $text . '</p>';
