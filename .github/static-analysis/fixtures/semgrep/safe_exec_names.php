<?php
// Fixture (#190 DoD01): names that merely contain exec or system, a constant command.
// Expected: no finding
// Never run, also not when somebody asks a web server for it.
defined('MOODLE_INTERNAL') || die();
execution_queue::enqueue(1);
system_health::health();
exec('uptime', $out);
