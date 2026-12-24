<?php
// Fixture (#190 DoD01): names that merely contain exec or system, a constant command.
// Expected: no finding
execution_queue::enqueue(1);
system_health::health();
exec('uptime', $out);
