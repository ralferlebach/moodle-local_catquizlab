<?php
// Fixture (#190 AK03, 0.8.0): json_encode() is no HTML escaping; a "</script>" in the value ends the script block.
// Expected: moodle-json-into-html
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
$label = optional_param('label', '', PARAM_TEXT);
echo '<script>var label = ' . json_encode($label) . ';</script>';
echo html_writer::tag('script', 'var x = ' . json_encode($label, JSON_PRETTY_PRINT) . ';');
