<?php
// Checks the analysers against the fixtures (#190 DoD01): each fixture names the finding it must produce in its
// "// Expected:" line, or "no finding". Exit 1 when a fixture misses its finding, a safe one gets one, a report is
// missing or names a file that is not a fixture - so an analyser that does not run, or runs without its rules,
// cannot pass.
// Usage: php fixture-check.php psalm <directory of psalm json reports, one per fixture: <fixture>.json> <fixture dir>
//        php fixture-check.php semgrep <semgrep json report> <fixture dir>
if (PHP_SAPI !== 'cli') {
    exit(1);
}

[, $tool, $report, $dir] = $argv + [1 => '', 2 => '', 3 => ''];
$dir = rtrim((string) realpath($dir), '/') . '/';
if ($dir === '/') {
    echo "$tool: no fixture directory\n";
    exit(1);
}
$found = [];
if ($tool === 'psalm') {
    // One Psalm run per fixture: Psalm reports a taint path once per sink, so fixtures sharing a sink would hide
    // each other. A report names the fixture's copy; it is counted for the fixture of the same name.
    foreach (glob($dir . '*.php') as $fixture) {
        $file = $report . '/' . basename($fixture, '.php') . '.json';
        $json = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($json)) {
            echo "psalm: no report for " . basename($fixture) . " - Psalm did not finish\n";
            exit(1);
        }
        foreach ($json as $issue) {
            if (($issue['severity'] ?? '') !== 'error') {
                continue;
            }
            $path = basename((string) $issue['file_path']) === basename($fixture) ? $fixture : (string) $issue['file_path'];
            $found[$path][] = (string) $issue['type'];
        }
    }
} else if ($tool === 'semgrep') {
    $json = is_file($report) ? json_decode((string) file_get_contents($report), true) : null;
    if (!is_array($json)) {
        echo "semgrep: no report at $report\n";
        exit(1);
    }
    foreach ((array) ($json['results'] ?? []) as $result) {
        $found[(string) realpath((string) $result['path'])][] = (string) $result['check_id'];
    }
    if (!empty($json['errors'])) {
        echo "semgrep: the scan reported errors\n";
        exit(1);
    }
} else {
    echo "usage: fixture-check.php psalm|semgrep <report> <fixture dir>\n";
    exit(2);
}
$failed = 0;
$checked = 0;
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
$fixtures = [];
foreach ($files as $file) {
    $path = $file->getPathname();
    if (!preg_match('/(?:\/\/|\{\{!|#)\s*Expected:\s*(.+?)\s*(?:\}\}|$)/m', (string) file_get_contents($path), $m)) {
        continue;
    }
    $fixtures[$path] = true;
    $checked++;
    $expected = trim($m[1]);
    $got = array_values(array_unique($found[$path] ?? []));
    sort($got);
    $short = substr($path, strlen($dir));
    if ($expected === 'no finding') {
        $ok = $got === [];
    } else {
        $ok = false;
        foreach ($got as $type) {
            // Semgrep's check ids carry the rule file's path in front of the rule id.
            if ($type === $expected || substr($type, -strlen('.' . $expected)) === '.' . $expected) {
                $ok = true;
            }
        }
    }
    printf("%s %-40s expected: %-28s found: %s\n", $ok ? 'PASS' : 'FAIL', $short, $expected,
        $got === [] ? '-' : implode(', ', $got));
    $failed += $ok ? 0 : 1;
}
foreach (array_keys($found) as $path) {
    if (!isset($fixtures[$path])) {
        printf("FAIL %s: a finding outside the fixtures\n", $path);
        $failed++;
    }
}
printf("%s: %d fixtures, %d failed\n", $tool, $checked, $failed);
exit($failed === 0 && $checked > 0 ? 0 : 1);
