<?php
// Fixture (#190 DoD01), never part of the plugin: a PARAM_NOTAGS request value through html_writer::div, echoed.
// Expected: TaintedHtml
require(__DIR__ . '/../../../../config.php');
$text = optional_param('text', '', PARAM_NOTAGS);
echo \html_writer::div($text, 'box');
