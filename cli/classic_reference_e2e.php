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
 * #198 DoD03 with real workers: one CLASSIC source, two targets of other budgets, the reference across campaigns.
 *
 * --define: three experiments of one design (seed, model, pool, persons), played by the real workers through the
 * execution line: Short (CLASSIC and lowestsub, 3 twins), Middle (lowestsub, larger budget, 3 twins), Long (lowestsub,
 * larger budget still, 4 twins — the fourth has no CLASSIC partner in Short). CLASSIC is played once, in Short only.
 *
 * --check: once every sitting is collected. Assigns Short as the reference of Middle and of Long, then checks:
 * CLASSIC played exactly once; both assignments compatible; every valid target sitting paired, with the same Short
 * sittings in both contrasts and the items both answered scored the same (real stored scores, not the oracle); Long's
 * fourth twin said as without a reference, nobody paired in its place; a pooled selection pairs nothing across the
 * campaigns (no inflated N); the pages (results, reference page), the pair list CSV and the research package show
 * the same pairs; with Rscript, the package's R re-analysis reproduces the dashboard. Exit 1 on anything else.
 *
 *     php cli/classic_reference_e2e.php --define
 *     php cli/classic_reference_e2e.php --check --short=S --middle=M --long=L [--out=DIR] [--rscript=PATH]
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\acceptance_client;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\classic_reference;
use local_catquizlab\local\execution_queue;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\mode_detection;
use local_catquizlab\local\research_package;
use local_catquizlab\local\results_query;

[$options] = cli_get_params(['define' => false, 'check' => false, 'short' => 0, 'middle' => 0, 'long' => 0,
    'out' => '/tmp/catquizlab-classicref', 'rscript' => '', 'help' => false], ['h' => 'help']);
$admin = get_admin();
if (!$admin) {
    cli_error('No site administrator.');
}
\core\session\manager::set_user($admin);

if ($options['define']) {
    $ids = ['Short' => 0, 'Middle' => 0, 'Long' => 0];
    $campaigns = [['Short', ['classic', 'lowestsub'], 6, 3], ['Middle', ['lowestsub'], 8, 3], ['Long', ['lowestsub'], 10, 4]];
    foreach ($campaigns as [$name, $strategies, $maxitems, $persons]) {
        $d = experiment_definition::example_baseline();
        $d['name'] = '#198 ' . $name;
        $d['seed'] = 19821;
        $d['model'] = '2pl';
        $d['replications'] = 1;
        $d['persons']['count'] = $persons;
        $d['persons']['stratum'] = 'subscalevariation';
        $d['persons']['severity'] = 'medium';
        $d['strategy'] = $strategies[0];
        $d['sweep']['factors']['strategy'] = $strategies;
        $d['pool']['scales'] = ['categories' => 1, 'subcategories' => 2, 'itemspersubscale' => 6];
        $d['budgets'] = ['global' => ['minitems' => 4, 'maxitems' => $maxitems],
            'subscale' => ['minitems' => 2, 'maxitems' => 6], 'se' => ['min' => 0.35, 'max' => 1.0]];
        $saved = experiment_service::save($d);
        if (!isset($saved['id']) || (int) $saved['id'] <= 0) {
            cli_error('Not defined: ' . json_encode($saved));
        }
        $ids[$name] = (int) $saved['id'];
    }
    $accepted = execution_queue::accept_batch(array_values($ids));
    // Sittings: Short 2 strategies × 3 twins, Middle 3, Long 4.
    echo 'Defined experiments short=' . $ids['Short'] . ' middle=' . $ids['Middle'] . ' long=' . $ids['Long']
        . ' sittings=13. Accepted: ' . json_encode($accepted['ok']) . "\n";
    exit($accepted['ok'] ? 0 : 1);
}

if (!$options['check']) {
    echo "php cli/classic_reference_e2e.php --define | --check --short=S --middle=M --long=L [--out=DIR] [--rscript=PATH]\n";
    exit($options['help'] ? 0 : 2);
}

$short = (int) $options['short'];
$middle = (int) $options['middle'];
$long = (int) $options['long'];
$out = (string) $options['out'];
make_writable_directory($out);
$problems = [];
// A page as text, without scripts or forms: no sesskey of the temporary user in the evidence.
$astext = static function (string $html): string {
    $html = (string) preg_replace('~<(script|style|form)\b.*?</\1>~is', '', $html);
    return trim((string) preg_replace('/[ \t]*\n\s*/', "\n", html_entity_decode(strip_tags($html))));
};
$fail = static function (string $what) use (&$problems): void {
    $problems[] = $what;
    cli_writeln('PROBLEM ' . $what);
};
$classicof = static function (int $experimentid): array {
    $filter = $experimentid > 0 ? ['experimentid' => $experimentid] : [];
    $analysis = mode_detection::analyse(mode_detection::sittings(new results_query($filter)));
    return $analysis['targets'][mode_detection::DEFICIT]['baselines'][mode_detection::CLASSIC] ?? [];
};

// Every sitting played and collected (or validated since); CLASSIC in Short alone.
$sittings = ['short' => 6, 'middle' => 3, 'long' => 4];
foreach (['short' => $short, 'middle' => $middle, 'long' => $long] as $label => $experimentid) {
    [$insql, $params] = $DB->get_in_or_equal([attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_VALIDATED]);
    $collected = $DB->count_records_sql(
        "SELECT COUNT(a.id) FROM {local_catquizlab_attempt} a
           JOIN {local_catquizlab_run} r ON r.id = a.runid WHERE r.experimentid = ? AND a.status $insql",
        array_merge([$experimentid], $params)
    );
    $all = $DB->count_records_sql(
        "SELECT COUNT(a.id) FROM {local_catquizlab_attempt} a
           JOIN {local_catquizlab_run} r ON r.id = a.runid WHERE r.experimentid = ?",
        [$experimentid]
    );
    cli_writeln("$label: experiment $experimentid, $collected of $all sitting(s) collected, {$sittings[$label]} planned");
    if ($collected !== $all || $all !== $sittings[$label]) {
        $fail("$label: not every planned sitting collected");
    }
    $runs = (new results_query(['experimentid' => $experimentid]))->runs();
    $classic = count(array_filter($runs, static fn(array $r): bool => $r['strategy'] === classic_reference::STRATEGY));
    if ($classic !== ($label === 'short' ? 1 : 0)) {
        $fail("$label: $classic CLASSIC run(s)");
    }
}
$internal = $classicof($short);

// The assignments: compatible, recorded, nothing of Short changed.
$before = $DB->get_records_sql("SELECT a.id, a.status, a.tracejson, a.timemodified FROM {local_catquizlab_attempt} a
    JOIN {local_catquizlab_run} r ON r.id = a.runid WHERE r.experimentid = ? ORDER BY a.id", [$short]);
foreach (['middle' => $middle, 'long' => $long] as $label => $target) {
    $compat = classic_reference::compatibility($target, $short);
    cli_writeln("$label: compatibility " . ($compat['ok'] ? 'ok' : 'NOT ok: ' . implode(', ', $compat['problems'])));
    if (!$compat['ok']) {
        $fail("$label: not compatible");
        continue;
    }
    if (classic_reference::active($target) === null) {
        classic_reference::assign($target, $short, '#198 DoD03 worker E2E', (int) $admin->id);
    }
}
classic_reference::reset_caches();

// The pairs, contrast by contrast, with the real stored scores of the items both sittings answered.
$referenced = [];
foreach (['middle' => $middle, 'long' => $long] as $label => $target) {
    $comparison = $classicof($target);
    $reference = classic_reference::sittings($target);
    cli_writeln(sprintf(
        '%s: %d pair(s) of %d pairable, %d reference sitting(s), %d out of the reference',
        $label,
        $comparison['pairs'] ?? 0,
        $comparison['pairable'] ?? 0,
        count($reference['sittings']),
        count($reference['excluded'])
    ));
    if (empty($comparison['paired']) || ($comparison['pairs'] ?? 0) !== ($comparison['pairable'] ?? -1)) {
        $fail("$label: not every valid target sitting paired");
    }
    $refs = [];
    foreach ($reference['sittings'] as $sitting) {
        $refs[] = (int) $sitting['reference']['sourceattemptid'];
    }
    sort($refs);
    $referenced[$label] = $refs;
    foreach ($reference['excluded'] as $excluded) {
        cli_writeln("  out of the reference: twin {$excluded['twinid']}: {$excluded['reason']}");
    }
    $common = 0;
    foreach (classic_reference::pair_rows($target) as $row) {
        if ($row['pairstatus'] !== 'paired') {
            cli_writeln("  pair list: {$row['twinid']} {$row['strategy']} {$row['pairstatus']} {$row['pairreason']}");
            continue;
        }
        $observation = null;
        $targetquery = new results_query(['runid' => (int) $row['targetrunid'], 'validity' => 'all']);
        foreach ($targetquery->each_observation() as $o) {
            if ((int) $o['attemptid'] === (int) $row['targetattemptid']) {
                $observation = $o;
            }
        }
        $targetscores = $observation === null ? null : classic_reference::target_scores($observation);
        $refscores = [];
        foreach ($reference['sittings'] as $pairkey => $sitting) {
            if ((int) $sitting['reference']['sourceattemptid'] === (int) $row['referenceattemptid']) {
                $refscores = (array) ($reference['itemscores'][$pairkey] ?? []);
            }
        }
        $shared = array_intersect_key((array) $targetscores, $refscores);
        $same = count(array_filter(array_keys($shared), static fn(string $k): bool =>
            abs($shared[$k] - $refscores[$k]) < 1e-9));
        cli_writeln(sprintf(
            '  pair %s: target %d / reference %d, %d common item(s), %d with the same stored score',
            $row['twinid'],
            $row['targetattemptid'],
            $row['referenceattemptid'],
            count($shared),
            $same
        ));
        if ($shared === [] || $same !== count($shared)) {
            $fail("$label: pair {$row['twinid']} without common items of the same score");
        }
        $common += count($shared);
    }
    if ($common === 0) {
        $fail("$label: no common item checked");
    }
}
if ($referenced['middle'] !== $referenced['long']) {
    $fail('the two contrasts do not use the same CLASSIC sittings');
}
// Long's fourth twin: no partner in Short, said, nobody in its place. Its own sitting may be out first for another
// reason (pair_rows() says the first that applies; target-invalid comes before the missing reference).
$longrows = iterator_to_array(classic_reference::pair_rows($long), false);
$fourth = array_values(array_filter($longrows, static fn(array $r): bool =>
    $r['twinid'] === 'r001-t00004' && $r['contrast'] !== ''));
if (
    count($fourth) !== 1 || $fourth[0]['pairstatus'] !== 'excluded' || $fourth[0]['referenceattemptid'] !== null
    || !in_array($fourth[0]['pairreason'], ['no-reference-for-twin:twin-missing-in-source', 'target-invalid'], true)
) {
    $fail('long: the twin without a CLASSIC partner is paired or not said: ' . json_encode($fourth));
}
$missing = array_filter(classic_reference::sittings($long)['excluded'], static fn(array $e): bool =>
    $e['twinid'] === 'r001-t00004' && $e['reason'] === 'twin-missing-in-source');
if ($missing === []) {
    $fail('long: the fourth twin is not said missing in the source');
}
// Not pooled: a selection of every experiment pairs within each experiment only — as many pairs as the experiments of the
// site have one by one (on a site with one play of this fixture: Short's own).
$pooled = $classicof(0);
$alone = 0;
foreach ($DB->get_fieldset_sql('SELECT DISTINCT experimentid FROM {local_catquizlab_run}') as $each) {
    classic_reference::reset_caches();
    // Without its assignment: the pairs of the experiment's own CLASSIC runs, as a pooled selection makes them.
    $alone += (int) ($classicof((int) $each)['pairs'] ?? 0) * (classic_reference::active((int) $each) === null ? 1 : 0);
}
cli_writeln(sprintf(
    'pooled selection: %d CLASSIC pair(s); each experiment alone: %d (Short %d)',
    $pooled['pairs'] ?? 0,
    $alone,
    $internal['pairs'] ?? 0
));
if ((int) ($pooled['pairs'] ?? 0) !== $alone) {
    $fail('pooled: ' . ($pooled['pairs'] ?? 0) . ' pair(s), the experiments alone have ' . $alone);
}
$after = $DB->get_records_sql("SELECT a.id, a.status, a.tracejson, a.timemodified FROM {local_catquizlab_attempt} a
    JOIN {local_catquizlab_run} r ON r.id = a.runid WHERE r.experimentid = ? ORDER BY a.id", [$short]);
if (json_encode($before) !== json_encode($after)) {
    $fail('short: its sittings changed');
}

// The pages and the pair list, as an operator sees them.
[$user, $password] = acceptance_client::temporary_user('classicref', false);
$admins = (string) $CFG->siteadmins;
set_config('siteadmins', $admins . ',' . $user->id);
try {
    $client = new acceptance_client($user->username, $password, false);
    $base = $CFG->wwwroot . '/local/catquizlab/';
    $page = $client->get($base . 'results.php?experimentid=' . $middle . '&tab=deficits');
    file_put_contents($out . '/results-middle-deficits.txt', $astext($page['body']));
    if ($page['status'] !== 200 || !str_contains($page['body'], 'data-region="catquizlab-classicref"')) {
        $fail('results page: the CLASSIC reference is not shown');
    }
    $refpage = $client->get($base . 'classicref.php?experimentid=' . $long);
    file_put_contents($out . '/classicref-long.txt', $astext($refpage['body']));
    if ($refpage['status'] !== 200 || !str_contains($refpage['body'], 'twin-missing-in-source')) {
        $fail('reference page: the twin missing in the source is not shown');
    }
    $csv = $client->get($base . 'classicref.php?experimentid=' . $middle . '&action=export');
    file_put_contents($out . '/pairs-middle.csv', $csv['body']);
    $lines = array_values(array_filter(explode("\n", trim($csv['body']))));
    $rows = count(iterator_to_array(classic_reference::pair_rows($middle), false));
    if ($csv['status'] !== 200 || count($lines) !== $rows + 1) {
        $fail('pair list CSV: ' . (count($lines) - 1) . " row(s), $rows expected");
    }
} finally {
    set_config('siteadmins', $admins);
    acceptance_client::remove_user($user);
}

// The research package, and its R re-analysis where R is there.
$zip = $out . '/package-middle.zip';
research_package::write_file(['experimentid' => $middle], $zip);
$dir = $out . '/package-middle';
remove_dir($dir);
make_writable_directory($dir);
$archive = new ZipArchive();
$archive->open($zip);
$archive->extractTo($dir);
$archive->close();
// A CSV file's rows, the escape given (PHP 8.4 deprecates relying on its default).
// Each row keyed by the header, as strings; none for a missing or empty file.
$csvrows = static function (string $file): array {
    $text = trim((string) @file_get_contents($file));
    $lines = array_map(
        static fn(string $l): array => array_map('strval', str_getcsv($l, ',', '"', '')),
        array_filter(explode("\n", $text))
    );
    $header = array_shift($lines) ?? [];
    $rows = [];
    foreach ($lines as $line) {
        if (count($line) === count($header)) {
            $rows[] = array_combine($header, $line);
        }
    }
    return $rows;
};
$pairs = $csvrows($dir . '/data/classic_reference_pairs.csv');
$paired = count(array_filter($pairs, static fn(array $r): bool =>
    ($r['pairstatus'] ?? '') === 'paired' && ($r['contrast'] ?? '') === 'deficit'));
if ($paired !== (int) ($classicof($middle)['pairs'] ?? -1)) {
    $fail("research package: $paired paired row(s), the page compares " . ($classicof($middle)['pairs'] ?? 0));
}
$rscript = (string) $options['rscript'];
if ($rscript !== '') {
    $command = escapeshellarg($rscript) . ' ' . escapeshellarg($dir . '/reanalysis/run_all.R') . ' '
        . escapeshellarg($dir) . ' --out=' . escapeshellarg($dir . '/out') . ' 2>&1';
    exec($command, $routput, $rstatus);
    file_put_contents($out . '/r-reanalysis.txt', implode("\n", $routput));
    $failed = 0;
    $classicrows = 0;
    $lines = $csvrows($dir . '/out/comparison.csv');
    foreach ($lines as $row) {
        $failed += ($row['status'] ?? '') === 'PASS' ? 0 : 1;
        $classicrows += ($row['tab'] ?? '') === 'detection' && str_contains($row['group'] ?? '', '|classic|paired') ? 1 : 0;
    }
    cli_writeln("R re-analysis: exit $rstatus, " . count($lines) . " figure(s), $failed not as the dashboard, "
        . "$classicrows of the CLASSIC pairs");
    if ($rstatus !== 0 || $failed > 0 || $classicrows === 0) {
        $fail('R re-analysis does not reproduce the dashboard\'s CLASSIC comparison');
    }
}

cli_writeln($problems === [] ? 'PASS' : 'FAIL (' . count($problems) . ')');
exit($problems === [] ? 0 : 1);
