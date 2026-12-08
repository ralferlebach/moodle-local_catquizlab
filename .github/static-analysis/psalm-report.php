<?php
// Psalm's findings for local_catquizlab (#190 AK01): counts by type, the plugin's own findings in full, the findings
// in Moodle core files (which Psalm analyses where a CLI script includes them) apart. Exit 1 when the plugin has a
// finding of error severity, or when the report is missing (Psalm did not finish).
// Usage: php psalm-report.php <psalm json report> <plugin dir>
[, $report, $plugin] = $argv + [1 => '', 2 => ''];
$json = is_file($report) ? json_decode((string) file_get_contents($report), true) : null;
if (!is_array($json)) {
    echo "psalm: no report at $report - Psalm did not finish\n";
    exit(1);
}
$plugin = rtrim(realpath($plugin) ?: $plugin, '/') . '/';
$own = [];
$core = [];
foreach ($json as $issue) {
    if (($issue['severity'] ?? '') !== 'error') {
        continue;
    }
    if (strpos((string) $issue['file_path'], $plugin) === 0) {
        $own[] = $issue;
    } else {
        $core[] = $issue;
    }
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
    printf("%s:%d %s: %s\n", substr($issue['file_path'], strlen($plugin)), $issue['line_from'], $issue['type'],
        $issue['message']);
}
exit($own === [] ? 0 : 1);
