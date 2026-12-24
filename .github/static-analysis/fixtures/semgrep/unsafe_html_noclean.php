<?php
// Fixture (#190 AK03, 0.8.0): format_text() with noclean leaves the HTML as it is.
// Expected: moodle-format-text-noclean
$text = optional_param('text', '', PARAM_RAW);
echo html_writer::div(format_text($text, FORMAT_HTML, ['noclean' => true]), 'box');
