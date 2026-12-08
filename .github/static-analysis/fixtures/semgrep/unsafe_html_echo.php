<?php
// Fixture (#190 DoD01): a PARAM_NOTAGS value echoed.
// Expected: moodle-html-from-request
$text = optional_param('text', '', PARAM_NOTAGS);
echo '<p>' . $text . '</p>';
