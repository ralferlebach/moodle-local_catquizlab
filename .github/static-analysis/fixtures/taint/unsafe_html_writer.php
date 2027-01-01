<?php
// Fixture (#190 DoD01), never part of the plugin: a PARAM_NOTAGS request value through html_writer::div, echoed.
// Expected: TaintedHtml
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
require(__DIR__ . '/../../../../config.php');
$text = optional_param('text', '', PARAM_NOTAGS);
echo \html_writer::div($text, 'box');
