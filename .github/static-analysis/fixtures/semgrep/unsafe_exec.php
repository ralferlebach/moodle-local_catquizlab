<?php
// Fixture (#190 DoD01), never part of the plugin: a command built from a variable.
// Expected: moodle-exec-use
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
$file = $argv[1];
exec("ls " . $file, $out);
