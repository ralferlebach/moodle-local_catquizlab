<?php
// Psalm's findings for local_catquizlab (#190 AK01): counts by type, the plugin's own findings in full, the findings
// in Moodle core files (which Psalm analyses where a CLI script includes them) apart. Exit 1 when the plugin has a
// finding of error severity, or when the run cannot be trusted (#190 AK04):
// - no report, or not Psalm's: a JSON list of issues, each with severity (error|info), type, file_path, line_from and
//   message;
// - an issue whose file is neither in the plugin nor a file that exists (it would drop out of the plugin's scope);
// - Psalm's exit status (--rc=N, run.sh passes it) other than 0 (no error-level issue) or 2 (error-level issues
//   found), or one that does not fit the report: 0 with an error-level issue of the plugin in it, 2 without any
//   error-level issue. A crash, a configuration error or a timeout ends with another status, or leaves a report that
//   does not fit. Exit status 0 with error-level issues in Moodle core files only is not a contradiction (2026120900):
//   Psalm's exit status does not always count an issue outside the project's files (CI 48176487119, taint on 4.5 and
//   5.3: exit 0, one TaintedHtml in core); they are listed apart and decide nothing.
// Usage: php psalm-report.php <psalm json report> <plugin dir> [--rc=N]
if (PHP_SAPI !== 'cli') {
    exit(1);
}

$args = array_slice($argv, 1);
$rc = null;
foreach ($args as $i => $arg) {
    if (strncmp($arg, '--rc=', 5) === 0) {
        $rc = substr($arg, 5);
        unset($args[$i]);
    }
}
[$report, $plugin] = array_values($args) + [0 => '', 1 => ''];
$fail = static function (string $why): void {
    echo "psalm: $why\n";
    exit(1);
};
$json = is_file($report) ? json_decode((string) file_get_contents($report), true) : null;
if (!is_array($json)) {
    $fail("no report at $report - Psalm did not finish");
}
if (!array_is_list($json)) {
    $fail("$report is not Psalm's report (a list of issues)");
}
if ($rc !== null && !in_array($rc, ['0', '2'], true)) {
    $fail("Psalm ended with exit status $rc (0: clean, 2: issues found; anything else: it did not finish properly)");
}
$pluginreal = realpath($plugin);
if ($pluginreal === false || !is_dir($pluginreal)) {
    $fail("plugin directory $plugin not found");
}
$pluginreal = rtrim($pluginreal, '/') . '/';
$own = [];
$core = [];
$errors = 0;
foreach ($json as $n => $issue) {
    if (!is_array($issue) || !in_array($issue['severity'] ?? null, ['error', 'info'], true)
            || !is_string($issue['type'] ?? null) || $issue['type'] === ''
            || !is_string($issue['file_path'] ?? null) || $issue['file_path'] === ''
            || !is_int($issue['line_from'] ?? null) || !is_string($issue['message'] ?? null)) {
        $fail("issue $n of $report lacks its severity, type, file, line or message");
    }
    // Absolute, or relative to the plugin (Psalm runs from there).
    $path = $issue['file_path'][0] === '/' ? $issue['file_path'] : $pluginreal . $issue['file_path'];
    $real = realpath($path);
    if ($real === false) {
        $fail("issue $n of $report names a file that does not exist: {$issue['file_path']}");
    }
    if ($issue['severity'] !== 'error') {
        continue;
    }
    $errors++;
    if (strpos($real, $pluginreal) === 0) {
        $issue['relpath'] = substr($real, strlen($pluginreal));
        $own[] = $issue;
    } else {
        $core[] = $issue;
    }
}
if ($rc === '0' && $own !== []) {
    $fail('exit status 0, but the report holds ' . count($own) . ' error-level issue(s) of the plugin');
}
if ($rc === '2' && $errors === 0) {
    $fail('exit status 2 (issues found), but the report holds none: an incomplete report');
}
$bytype = static function (array $issues): array {
    $count = [];
    foreach ($issues as $issue) {
        $count[$issue['type']] = ($count[$issue['type']] ?? 0) + 1;
    }
    arsort($count);

    return $count;
};
printf("plugin findings: %d\n", count($own));
foreach ($bytype($own) as $type => $n) {
    printf("  %5d %s\n", $n, $type);
}
printf("Moodle core findings (not this plugin's, listed only): %d\n", count($core));
foreach ($bytype($core) as $type => $n) {
    printf("  %5d %s\n", $n, $type);
}
echo "\n";
foreach ($own as $issue) {
    printf("%s:%d %s: %s\n", $issue['relpath'], $issue['line_from'], $issue['type'], $issue['message']);
}
exit($own === [] ? 0 : 1);
