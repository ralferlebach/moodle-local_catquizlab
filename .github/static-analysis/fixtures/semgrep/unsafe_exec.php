<?php
// Fixture (#190 DoD01), never part of the plugin: a command built from a variable.
// Expected: moodle-exec-use
$file = $argv[1];
exec("ls " . $file, $out);
