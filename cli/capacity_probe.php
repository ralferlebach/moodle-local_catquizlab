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
 * A small load probe of the shares of the site's capacity (#218 DoD02): the same heavy jobs begun at once, without and with
 * shares, by real processes; and what a light query of somebody else takes meanwhile.
 *
 * Each job is computing in the database (no table is read or written), sized to about half a second alone. Measured per
 * round: the time from asking to beginning (median, longest), the time of all jobs, jobs per second, the most that ran at
 * once, the jobs' time in the database, and the light query's median.
 *
 * What must hold, set before measuring, for J jobs, S shares and one job alone taking A seconds:
 *   peak       never more than S at once: more is an overbooking, whatever the machine.
 *   complete   all J jobs done once: none is lost or starved.
 *   duration   at most 2.5 * A * J / S + 3 s: the ideal is A * J / S; the rest is starting processes, handing over, and
 *              jobs that share the database's processors.
 *   database   a job's time in the database with shares not above 1.5 times that without: waiting is not to make work dearer.
 * The figures without shares are the comparison, not a limit. Exit 0 when all of it holds, 1 otherwise.
 *
 * Options: --jobs=12, --processes=4 (the ad-hoc tasks Moodle would run at once; one fewer are the shares), --report=FILE.
 * Internal: --child, --object, --start, --shares, --size.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\work_budget;

[$options] = cli_get_params(['jobs' => 12, 'processes' => 4, 'report' => '', 'child' => false, 'object' => '', 'start' => 0,
    'shares' => 0, 'size' => 0]);

// One job: computing in the database; how much is given, the seconds are returned.
$job = static function (int $size): float {
    global $DB;
    $begun = microtime(true);
    if ($DB->get_dbfamily() === 'postgres') {
        $DB->get_field_sql("SELECT COUNT(DISTINCT md5(CAST(n AS text))) FROM generate_series(1, {$size}) AS n");
    } else {
        $DB->get_field_sql("SELECT BENCHMARK({$size}, MD5('x'))");
    }

    return microtime(true) - $begun;
};

if (!empty($options['child'])) {
    $shares = (int) $options['shares'];
    work_budget::$figures = ['processes' => $shares + 1, 'connections' => null, 'throttled' => false];
    while (microtime(true) < (float) $options['start']) {
        usleep(1000);
    }
    $asked = microtime(true);
    while ($shares > 0 && !work_budget::take(work_budget::BULK, (string) $options['object'])['ok']) {
        usleep(random_int(20000, 60000));
    }
    $from = microtime(true);
    $database = $job((int) $options['size']);
    $to = microtime(true);
    work_budget::give(work_budget::BULK, (string) $options['object']);
    echo json_encode(['asked' => $asked, 'from' => $from, 'to' => $to, 'database' => $database]);
    exit(0);
}

$jobs = max(1, (int) $options['jobs']);
$shares = max(1, (int) $options['processes'] - 1);
if ($DB->record_exists_select('local_catquizlab_budget', "object NOT LIKE 'capacity-probe-%'")) {
    cli_error('The lab is at work here; the probe would wait for it and hold it up.');
}
// A size that takes about half a second alone on this machine.
$size = 20000;
while (($alone = $job($size)) < 0.4 && $size < 100000000) {
    $size = (int) ($size * max(1.5, min(5, 0.5 / max(0.001, $alone))));
}
$alone = min($job($size), $job($size));

$median = static function (array $values): float {
    sort($values);

    return $values === [] ? 0.0 : (float) $values[intdiv(count($values), 2)];
};
$round = static function (int $shares) use ($jobs, $size, $median, $DB): array {
    $start = microtime(true) + 1.5;
    $started = [];
    for ($i = 0; $i < $jobs; $i++) {
        $command = [PHP_BINARY, __FILE__, '--child', '--object=capacity-probe-' . $i, '--start=' . $start, '--shares=' . $shares,
            '--size=' . $size];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        if ($process === false) {
            cli_error('proc_open failed.');
        }
        $started[] = [$process, $pipes[1]];
    }
    $light = [];
    $answers = [];
    while (count($answers) < count($started)) {
        $begun = microtime(true);
        $DB->count_records('local_catquizlab_budget');
        if ($begun >= $start) {
            $light[] = (microtime(true) - $begun) * 1000;
        }
        usleep(50000);
        foreach ($started as $i => [$process, $pipe]) {
            if (!isset($answers[$i]) && !proc_get_status($process)['running']) {
                $answers[$i] = (array) json_decode((string) stream_get_contents($pipe), true);
                proc_close($process);
            }
        }
    }
    $done = array_filter($answers, static fn(array $a): bool => isset($a['to']));
    $waited = array_map(static fn(array $a): float => $a['from'] - $a['asked'], $done);
    $duration = $done === [] ? 0.0 : max(array_map(static fn(array $a): float => (float) $a['to'], $done)) - $start;

    return ['done' => count($done), 'peak' => $done === [] ? 0 : max(array_map(static fn(array $one): int => count(array_filter(
        $done,
        static fn(array $other): bool => $other['from'] <= $one['from'] && $one['from'] < $other['to']
    )), $done)), 'seconds' => round($duration, 2), 'persecond' => round(count($done) / max(0.01, $duration), 2),
        'waitmedian' => round($median($waited), 2), 'waitmax' => $waited === [] ? 0 : round(max($waited), 2),
        'databaseperjob' => round($median(array_column($done, 'database')), 3), 'lightms' => round($median($light), 1)];
};
$report = ['database' => $DB->get_dbfamily(), 'jobs' => $jobs, 'shares' => $shares, 'alone' => round($alone, 3),
    'without' => $round(0), 'with' => $round($shares)];
$limit = round(2.5 * $alone * $jobs / $shares + 3, 2);
$with = $report['with'];
$report['checks'] = [
    'peak' => ['limit' => $shares, 'is' => $with['peak'], 'ok' => $with['peak'] <= $shares],
    'complete' => ['limit' => $jobs, 'is' => $with['done'], 'ok' => $with['done'] === $jobs],
    'duration' => ['limit' => $limit, 'is' => $with['seconds'], 'ok' => $with['seconds'] <= $limit],
    'database' => ['limit' => round(1.5 * $report['without']['databaseperjob'], 3), 'is' => $with['databaseperjob'],
        'ok' => $with['databaseperjob'] <= 1.5 * $report['without']['databaseperjob']],
    'givenback' => ['limit' => 0, 'is' => $left = $DB->count_records('local_catquizlab_budget'), 'ok' => $left === 0],
];
$text = (string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
if ((string) $options['report'] !== '') {
    file_put_contents((string) $options['report'], $text . "\n");
}
cli_writeln($text);
exit(array_filter($report['checks'], static fn(array $check): bool => !$check['ok']) === [] ? 0 : 1);
