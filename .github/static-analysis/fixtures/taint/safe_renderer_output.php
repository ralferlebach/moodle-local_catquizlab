<?php
// Fixture (#190 DoD01), never part of the plugin: request text escaped by s() and format_string() before output.
// Expected: no finding
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
require(__DIR__ . '/../../../../config.php');
$text = optional_param('text', '', PARAM_RAW);
echo '<p>' . s($text) . '</p>';
echo \html_writer::div(format_string($text), 'box');
