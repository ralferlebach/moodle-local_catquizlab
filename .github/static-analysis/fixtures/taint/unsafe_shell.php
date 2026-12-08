<?php
// Fixture (#190 DoD01), never part of the plugin: a request value in a shell command.
// Expected: TaintedShell
require(__DIR__ . '/../../../../config.php');
$file = optional_param('file', '', PARAM_RAW);
shell_exec('ls ' . $file);
