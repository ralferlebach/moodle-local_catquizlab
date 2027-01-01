<?php
// Fixture (#190 DoD01), never part of the plugin: a request value in a shell command.
// Expected: TaintedShell
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
require(__DIR__ . '/../../../../config.php');
$file = optional_param('file', '', PARAM_RAW);
shell_exec('ls ' . $file);
