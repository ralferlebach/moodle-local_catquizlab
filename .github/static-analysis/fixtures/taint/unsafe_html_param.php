<?php
// Fixture (#190 DoD01), never part of the plugin: a PARAM_TEXT request value echoed as HTML.
// Expected: TaintedHtml
require(__DIR__ . '/../../../../config.php');
$text = optional_param('text', '', PARAM_TEXT);
echo '<p>' . $text . '</p>';
