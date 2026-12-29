<?php
// Semgrep's findings for local_catquizlab (#190 AK03): every finding is fixed, or listed in semgrep-exceptions.json
// with its reason - one site each (rule, file, and a piece of the matched line), no nosemgrep comments in the code.
// Exit 1 on a finding no exception covers, on an exception that matches no finding (it is stale: the code changed,
// the reason must be looked at again), on any scan error (timeout, parse error), when the report is missing or not
// Semgrep's report (#190 AK04: results, errors and the scanned paths, each result with its rule, file and line), and
// when the scan left out a production file of the plugin (a PHP, JavaScript or Mustache file outside the directories
// excluded on purpose: test code, amd/build, node_modules, vendor, .github).
// Usage: php semgrep-report.php <semgrep json report>[,<another>...] <plugin dir> <exceptions json>
if (PHP_SAPI !== 'cli') {
    exit(1);
}

[, $reports, $plugin, $exceptionsfile] = $argv + [1 => '', 2 => '', 3 => ''];
$json = ['results' => [], 'errors' => []];
$scanned = [];
foreach (explode(',', $reports) as $report) {
    $one = is_file($report) ? json_decode((string) file_get_contents($report), true) : null;
    if (!is_array($one) || !isset($one['results'])) {
        echo "semgrep: no report at $report - Semgrep did not finish\n";
        exit(1);
    }
    if (!is_array($one['results']) || !array_is_list($one['results']) || !isset($one['errors'])
            || !is_array($one['errors']) || !is_array($one['paths']['scanned'] ?? null) || $one['paths']['scanned'] === []) {
        echo "semgrep: $report is not a complete Semgrep report (results, errors, paths.scanned)\n";
        exit(1);
    }
    foreach ($one['results'] as $result) {
        if (!is_array($result) || !is_string($result['check_id'] ?? null) || !is_string($result['path'] ?? null)
                || !is_int($result['start']['line'] ?? null) || !is_string($result['extra']['lines'] ?? null)) {
            echo "semgrep: $report has a result without rule, file, line or matched text\n";
            exit(1);
        }
    }
    foreach ($one['paths']['scanned'] as $path) {
        $scanned[(string) (realpath((string) $path) ?: $path)] = true;
    }
    $json['results'] = array_merge($json['results'], $one['results']);
    $json['errors'] = array_merge($json['errors'], $one['errors']);
}
// Every production file the scan should have read (run.sh excludes the rest on purpose; Semgrep's default ignore
// leaves out test code: tests/, worker/test/).
$pluginreal = rtrim((string) (realpath($plugin) ?: $plugin), '/');
$skipdirs = ['node_modules', 'vendor', '.github', '.git', 'tests', 'test'];
$missing = [];
if (is_dir($pluginreal)) {
    $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
        new \RecursiveDirectoryIterator($pluginreal, \FilesystemIterator::SKIP_DOTS),
        static fn (\SplFileInfo $f): bool => !$f->isDir() || (!in_array($f->getFilename(), $skipdirs, true)
            && $f->getPathname() !== $pluginreal . '/amd/build')
    ));
    foreach ($files as $f) {
        if (preg_match('/\.(php|js|mustache)$/', $f->getFilename()) && !isset($scanned[$f->getPathname()])) {
            $missing[] = substr($f->getPathname(), strlen($pluginreal) + 1);
        }
    }
} else {
    echo "semgrep: plugin directory $plugin not found\n";
    exit(1);
}
if ($missing !== []) {
    sort($missing);
    printf("semgrep: %d production file(s) not scanned, e.g. %s\n", count($missing), implode(', ', array_slice($missing, 0, 5)));
    exit(1);
}
$exceptions = is_file($exceptionsfile) ? json_decode((string) file_get_contents($exceptionsfile), true) : null;
if (!is_array($exceptions) || !isset($exceptions['exceptions']) || !is_array($exceptions['exceptions'])) {
    echo "semgrep: no valid exception list at $exceptionsfile\n";
    exit(1);
}
$plugin = rtrim((string) (realpath($plugin) ?: $plugin), '/') . '/';
$failed = 0;
foreach ($json['errors'] as $error) {
    printf("ERROR %s: %s\n", (string) ($error['path'] ?? '-'), substr((string) ($error['message'] ?? json_encode($error)), 0, 300));
    $failed++;
}
// Registry rules replaced by a corrected copy in semgrep-moodle.yml (each with its reason in the exception list): their
// findings are not counted, the copy's are.
$replaced = [];
foreach ((array) ($exceptions['replaced'] ?? []) as $entry) {
    if (trim((string) ($entry['reason'] ?? '')) === '' || (string) ($entry['by'] ?? '') === '') {
        echo "semgrep: a replaced rule needs its replacement and reason\n";
        exit(1);
    }
    $replaced[] = (string) $entry['rule'];
}
$json['results'] = array_values(array_filter($json['results'], static function (array $result) use ($replaced): bool {
    foreach ($replaced as $rule) {
        if (substr((string) $result['check_id'], -strlen('.' . $rule)) === '.' . $rule) {
            return false;
        }
    }

    return true;
}));
$used = array_fill(0, count($exceptions['exceptions']), 0);
$open = [];
foreach ($json['results'] as $result) {
    $rule = (string) $result['check_id'];
    $path = (string) $result['path'];
    $path = strpos($path, $plugin) === 0 ? substr($path, strlen($plugin)) : ltrim(preg_replace('#^\./#', '', $path), '/');
    $line = (int) ($result['start']['line'] ?? 0);
    $lines = (string) ($result['extra']['lines'] ?? '');
    $covered = false;
    foreach ($exceptions['exceptions'] as $i => $exception) {
        $erule = (string) ($exception['rule'] ?? '');
        $matchesrule = $rule === $erule || substr($rule, -strlen('.' . $erule)) === '.' . $erule;
        if ($matchesrule && ($exception['file'] ?? '') === $path && (string) ($exception['match'] ?? '') !== ''
                && strpos($lines, (string) $exception['match']) !== false && trim((string) ($exception['reason'] ?? '')) !== '') {
            $used[$i]++;
            $covered = true;
            break;
        }
    }
    if (!$covered) {
        $open[] = sprintf('%s:%d %s: %s', $path, $line, preg_replace('/^.*\./', '', $rule),
            substr(trim(preg_replace('/\s+/', ' ', $lines)), 0, 160));
    }
}
foreach ($used as $i => $count) {
    if ($count === 0) {
        $e = $exceptions['exceptions'][$i];
        printf("STALE exception %d (%s in %s: %s) matches no finding\n", $i, $e['rule'] ?? '?', $e['file'] ?? '?',
            $e['match'] ?? '?');
        $failed++;
    }
}
printf("semgrep: %d findings, %d covered by exceptions, %d open, %d scan errors\n", count($json['results']),
    count($json['results']) - count($open), count($open), count($json['errors']));
foreach ($open as $line) {
    echo "OPEN $line\n";
}
exit($failed === 0 && $open === [] ? 0 : 1);
