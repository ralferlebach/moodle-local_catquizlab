<?php
// Fixture (#190 AK03, 0.8.0): format_text() with noclean leaves the HTML as it is.
// Expected: moodle-format-text-noclean
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
$text = optional_param('text', '', PARAM_RAW);
echo html_writer::div(format_text($text, FORMAT_HTML, ['noclean' => true]), 'box');
