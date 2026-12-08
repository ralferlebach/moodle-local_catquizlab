<?php
// Semgrep's findings for local_catquizlab (#190 AK03): every finding is fixed, or listed in semgrep-exceptions.json
// with its reason - one site each (rule, file, and a piece of the matched line), no nosemgrep comments in the code.
// Exit 1 on a finding no exception covers, on an exception that matches no finding (it is stale: the code changed,
// the reason must be looked at again), on any scan error (timeout, parse error), or when the report is missing.
// Usage: php semgrep-report.php <semgrep json report>[,<another>...] <plugin dir> <exceptions json>
[, $reports, $plugin, $exceptionsfile] = $argv + [1 => '', 2 => '', 3 => ''];
$json = ['results' => [], 'errors' => []];
foreach (explode(',', $reports) as $report) {
    $one = is_file($report) ? json_decode((string) file_get_contents($report), true) : null;
    if (!is_array($one) || !isset($one['results'])) {
        echo "semgrep: no report at $report - Semgrep did not finish\n";
        exit(1);
    }
    $json['results'] = array_merge($json['results'], $one['results']);
    $json['errors'] = array_merge($json['errors'], (array) ($one['errors'] ?? []));
}
$exceptions = is_file($exceptionsfile) ? json_decode((string) file_get_contents($exceptionsfile), true) : null;
if (!is_array($exceptions) || !isset($exceptions['exceptions']) || !is_array($exceptions['exceptions'])) {
    echo "semgrep: no valid exception list at $exceptionsfile\n";
    exit(1);
}
$plugin = rtrim((string) (realpath($plugin) ?: $plugin), '/') . '/';
$failed = 0;
foreach ((array) ($json['errors'] ?? []) as $error) {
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
    count($json['results']) - count($open), count($open), count((array) ($json['errors'] ?? [])));
foreach ($open as $line) {
    echo "OPEN $line\n";
}
exit($failed === 0 && $open === [] ? 0 : 1);
