<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * The worker admission with real workers on a real site (#184 DoD02/DoD03, re-audit 03.12.2026 §3.6), at a load this
 * machine carries and with short start intervals. For an experiment whose sittings are queued (smoke.php
 * --prepare-only) and a site configured for workers. For a CI site: it sets the limit, the start interval and the
 * load guard for the check and puts them back.
 *
 *  1. Launch: --workers processes, --stagger seconds apart. Every start is planned by the server (worker_planned, one
 *     planner), the planned starts are at least the interval apart, and no worker gets a sitting before its planned
 *     start (worker_admitted: actual >= planned). The workers then play.
 *  2. Outage: every worker process killed (SIGKILL, their browsers with them). A launch at once plans nothing — the
 *     slots are held by workers not yet stale. After the heartbeat timeout the launch plans the slots again, from now,
 *     the interval apart: no window of the outage made up, no burst.
 *  3. Adversarial: a caller the server does not know asks for a sitting three times while every slot is live — nothing
 *     handed out, the refusal written down once.
 *  4. The rates: heartbeats and claims per worker and minute while they played, from the lab's own records.
 *
 *     php local/catquizlab/cli/admission_check.php --experimentid=N [--workers=4] [--stagger=5] [--json=/path]
 *
 * Exit 0 PASS, 3 FAIL (with what failed).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\run_log;
use local_catquizlab\local\worker_launcher;
use local_catquizlab\local\worker_registry;

[$options] = cli_get_params(
    ['help' => false, 'experimentid' => 0, 'workers' => 4, 'stagger' => 5, 'json' => ''],
    ['h' => 'help']
);
$experimentid = (int) $options['experimentid'];
$workers = max(2, (int) $options['workers']);
$stagger = max(1, (int) $options['stagger']);
if ($options['help'] || $experimentid <= 0) {
    cli_writeln('php admission_check.php --experimentid=N [--workers=4] [--stagger=5] [--json=/path]');
    exit($options['help'] ? 0 : 1);
}
\local_catquizlab\local\cli_admin::login();
// None of the workers of an earlier check, which keep that one's faults, plays this one's sittings (#201).
\local_catquizlab\local\check_workers::begin();

$t0 = time();
$problems = [];
$report = ['experimentid' => $experimentid, 'workers' => $workers, 'stagger' => $stagger];
$say = static function (string $what) use ($t0): void {
    cli_writeln(sprintf('%+5ds  %s', time() - $t0, $what));
};
$events = static function (string $event, int $since): array {
    global $DB;

    $rows = $DB->get_records_select(
        'local_catquizlab_runlog',
        'event = :e AND timecreated >= :s',
        ['e' => $event, 's' => $since],
        'id ASC',
        'id, detail, timecreated'
    );

    return array_values(array_map(static fn(\stdClass $r): array => (json_decode((string) $r->detail, true) ?: [])
        + ['_at' => (int) $r->timecreated], $rows));
};
$killworkers = static function (): int {
    $n = 0;
    $pids = [];
    exec("pgrep -f 'worker/run_attempt.js' 2>/dev/null", $pids);
    foreach ($pids as $pid) {
        if ((int) $pid > 0 && posix_kill((int) $pid, 9)) {
            $n++;
        }
    }
    // Their browsers, which a killed Node leaves behind.
    $pids = [];
    exec("pgrep -f 'catquizlab.*chrom|puppeteer.*chrom' 2>/dev/null", $pids);
    foreach ($pids as $pid) {
        if ((int) $pid > 0) {
            posix_kill((int) $pid, 9);
        }
    }

    return $n;
};

// The check's settings, put back at the end.
$kept = [];
foreach (['worker_concurrency', 'worker_start_stagger', 'loadguard'] as $name) {
    $kept[$name] = get_config('local_catquizlab', $name);
}
register_shutdown_function(static function () use ($kept, $killworkers): void {
    $killworkers();
    foreach ($kept as $name => $value) {
        if ($value === false) {
            unset_config($name, 'local_catquizlab');
        } else {
            set_config($name, $value, 'local_catquizlab');
        }
    }
});
set_config('worker_concurrency', $workers, 'local_catquizlab');
set_config('worker_start_stagger', $stagger, 'local_catquizlab');
set_config('loadguard', json_encode(['checked' => time(), 'throttled' => false]), 'local_catquizlab');
$killworkers();
// The experiment holds the execution line for the check, as a long run's segment does.
$front = \local_catquizlab\local\execution_queue::take_front($experimentid, 'cli/admission_check.php', 30 * MINSECS);
if (empty($front['ok'])) {
    cli_writeln('FAIL: execution line not taken: ' . ($front['reason'] ?? ''));
    exit(3);
}
register_shutdown_function(static function () use ($experimentid): void {
    \local_catquizlab\local\execution_queue::release_front($experimentid, 'cli/admission_check.php ended');
});

// What the worker processes cost while they wait and play (#184 AK06, DoD03): resident memory and CPU time of each
// Node process from /proc, and whether it has started its browser — before its admission it must not have (#184 AK04/05,
// re-audit 05.12.2026: browser and idle resources only for admitted work).
$getconf = [];
exec('getconf CLK_TCK 2>/dev/null', $getconf);
$ticks = (int) trim($getconf[0] ?? '');
$ticks = $ticks > 0 ? $ticks : 100;
$samples = [];
$sample = static function (array $admittedids) use (&$samples, $ticks, $t0): void {
    $pids = [];
    exec("pgrep -f 'worker/run_attempt.js' 2>/dev/null", $pids);
    foreach ($pids as $pid) {
        $pid = (int) $pid;
        $cmd = $pid > 0 ? str_replace("\0", ' ', (string) @file_get_contents("/proc/{$pid}/cmdline")) : '';
        if ($cmd === '' || !preg_match('/--worker-id=(\S+)/', $cmd, $m)) {
            continue;
        }
        $status = (string) @file_get_contents("/proc/{$pid}/status");
        $stat = explode(' ', (string) @file_get_contents("/proc/{$pid}/stat"));
        $children = [];
        exec('pgrep -P ' . $pid . ' 2>/dev/null', $children);
        $browser = $children !== [];
        $samples[] = ['at' => time() - $t0, 'workerid' => $m[1], 'admitted' => in_array($m[1], $admittedids, true),
            'rssmb' => preg_match('/^VmRSS:\s+(\d+) kB/m', $status, $r) ? round((int) $r[1] / 1024, 1) : null,
            'cpuseconds' => isset($stat[14]) ? round(((int) $stat[13] + (int) $stat[14]) / $ticks, 2) : null,
            'browser' => $browser];
    }
};

// 1. Launch.
$launch = worker_launcher::launch_pool(worker_launcher::config_from_settings());
$say('launch: ' . json_encode(array_intersect_key($launch, array_flip(['launched', 'skipped', 'reason']))));
$deadline = time() + $workers * $stagger + 180;
do {
    sleep(2);
    $admitted = $events(run_log::WORKER_ADMITTED, $t0);
    $sample(array_column($admitted, 'workerid'));
} while (count($admitted) < $workers && time() < $deadline);
$waiting = array_values(array_filter($samples, static fn(array $x): bool => !$x['admitted']));
$browsing = array_values(array_filter($waiting, static fn(array $x): bool => $x['browser']));
$say(sprintf(
    'waiting processes: %d sample(s), resident max %s MB, CPU max %s s, with a browser before admission: %d',
    count($waiting),
    json_encode($waiting === [] ? null : max(array_column($waiting, 'rssmb'))),
    json_encode($waiting === [] ? null : max(array_column($waiting, 'cpuseconds'))),
    count($browsing)
));
if ($browsing !== []) {
    $problems[] = 'a worker started its browser before its admission: ' . json_encode($browsing[0]);
}
$report['processes'] = ['clockticks' => $ticks, 'samples' => $samples];
$planned = array_merge(...array_map(static fn(array $p): array => $p['planned'] ?? [], $events(
    run_log::WORKER_PLANNED,
    $t0
)));
$starts = array_column($planned, 'startsat');
sort($starts);
$gaps = [];
for ($i = 1; $i < count($starts); $i++) {
    $gaps[] = $starts[$i] - $starts[$i - 1];
}
$early = array_values(array_filter($admitted, static fn(array $a): bool => (int) ($a['planned'] ?? 0) > 0
    && (int) $a['actual'] < (int) $a['planned']));
$late = array_map(static fn(array $a): ?int => $a['late'] ?? null, $admitted);
$say(sprintf(
    'planned %d starts, gaps %s s; admitted %d, late by %s s; early %d',
    count($planned),
    json_encode($gaps),
    count($admitted),
    json_encode($late),
    count($early)
));
if (count($planned) !== $workers) {
    $problems[] = 'launch: ' . count($planned) . " starts planned for {$workers} workers";
}
if ($gaps !== [] && min($gaps) < $stagger) {
    $problems[] = 'launch: two starts closer than the interval: ' . json_encode($gaps);
}
if (count($admitted) !== $workers) {
    $problems[] = 'launch: ' . count($admitted) . " of {$workers} admitted";
}
if ($early !== []) {
    $problems[] = 'launch: a sitting before the planned start: ' . json_encode($early);
}
$report['launch'] = ['planned' => $planned, 'gaps' => $gaps, 'admitted' => $admitted];

// Let them play two minutes (the job's request report gives their heartbeat and claim rates for this window), their
// processes sampled as they play.
for ($i = 0; $i < 12; $i++) {
    sleep(10);
    $sample(array_column($admitted, 'workerid'));
}
$playingsamples = array_values(array_filter($samples, static fn(array $x): bool => $x['admitted']));
$say(sprintf(
    'admitted processes: %d sample(s), resident max %s MB, CPU max %s s',
    count($playingsamples),
    json_encode($playingsamples === [] ? null : max(array_column($playingsamples, 'rssmb'))),
    json_encode($playingsamples === [] ? null : max(array_column($playingsamples, 'cpuseconds')))
));
$report['processes']['samples'] = $samples;
$live = worker_registry::summary();
$say('playing: ' . json_encode(array_intersect_key($live, array_flip(['live', 'playing', 'ready', 'stale']))));
$report['playing'] = $live;

// 3. Adversarial, while every slot is live.
$intruder = 'admission-check-intruder';
$given = 0;
for ($i = 0; $i < 3; $i++) {
    try {
        $result = \local_catquizlab\external\job_claim::execute(
            $intruder,
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of($intruder)
        );
        $given += !empty($result['attemptid']) ? 1 : 0;
    } catch (\Throwable $e) {
        $say('intruder: ' . get_class($e) . ': ' . $e->getMessage());
    }
}
$refused = array_values(array_filter($events(run_log::WORKER_REFUSED, $t0), static fn(array $r): bool =>
    ($r['workerid'] ?? '') === $intruder));
$say("intruder: {$given} sittings handed out, refusals written: " . count($refused) . ' (' . json_encode(array_column(
    $refused,
    'state'
)) . ')');
if ($given !== 0) {
    $problems[] = "intruder: {$given} sittings handed out";
}
if (count($refused) !== 1) {
    $problems[] = 'intruder: ' . count($refused) . ' refusals written for three asks, not one';
}
$report['intruder'] = ['given' => $given, 'refused' => $refused];

// 2. Outage.
$killed = $killworkers();
$t2 = time();
worker_registry::reap();
$again = worker_launcher::launch_pool(worker_launcher::config_from_settings());
$plannednow = array_merge(...array_map(
    static fn(array $p): array => $p['planned'] ?? [],
    $events(run_log::WORKER_PLANNED, $t2)
));
$say("outage: {$killed} processes killed; a launch at once planned " . count($plannednow) . ' ('
    . json_encode(array_intersect_key($again, array_flip(['launched', 'skipped', 'reason']))) . ')');
if ($plannednow !== []) {
    $problems[] = 'outage: a launch at once planned ' . count($plannednow) . ' starts on slots still held';
}
sleep(worker_registry::HEARTBEAT_TIMEOUT + 20);
$t3 = time();
worker_registry::reap();
$after = worker_launcher::launch_pool(worker_launcher::config_from_settings());
$replanned = array_merge(...array_map(
    static fn(array $p): array => $p['planned'] ?? [],
    $events(run_log::WORKER_PLANNED, $t3)
));
$restarts = array_column($replanned, 'startsat');
sort($restarts);
$regaps = [];
for ($i = 1; $i < count($restarts); $i++) {
    $regaps[] = $restarts[$i] - $restarts[$i - 1];
}
$say(sprintf(
    'after the heartbeat timeout: planned %d, first %+d s from now, gaps %s s (%s)',
    count($replanned),
    ($restarts[0] ?? $t3) - $t3,
    json_encode($regaps),
    json_encode(array_intersect_key(
        $after,
        array_flip(['launched', 'skipped', 'reason'])
    ))
));
if (count($replanned) !== $workers) {
    $problems[] = 'restart: ' . count($replanned) . " starts planned for {$workers} free slots";
}
if ($restarts !== [] && $restarts[0] < $t3) {
    $problems[] = 'restart: a start planned in the past (a window of the outage made up)';
}
if ($regaps !== [] && min($regaps) < $stagger) {
    $problems[] = 'restart: a burst, two starts closer than the interval: ' . json_encode($regaps);
}
$report['restart'] = ['killed' => $killed, 'atonce' => $plannednow, 'replanned' => $replanned, 'gaps' => $regaps];
$deadline = time() + $workers * $stagger + 180;
do {
    sleep(5);
    $readmitted = $events(run_log::WORKER_ADMITTED, $t3);
} while (count($readmitted) < $workers && time() < $deadline);
$say('after the restart admitted: ' . count($readmitted));
if (count($readmitted) !== $workers) {
    $problems[] = 'restart: ' . count($readmitted) . " of {$workers} admitted again";
}
$report['readmitted'] = $readmitted;

$report['problems'] = $problems;
if ((string) $options['json'] !== '') {
    file_put_contents((string) $options['json'], json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}
if ($problems !== []) {
    cli_writeln('FAIL: ' . implode('; ', $problems));
    exit(3);
}
cli_writeln('PASS');
exit(0);
