<?php
// Fixture (#190 DoD01): request text escaped before output.
// Expected: no finding
$text = optional_param('text', '', PARAM_RAW);
echo '<p>' . s($text) . '</p>';
echo html_writer::div(format_string($text), 'box');
