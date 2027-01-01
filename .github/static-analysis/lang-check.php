<?php
// Checks that the plugin's language packs hold nothing but string assignments (#190 AK03), so that scanning them apart
// from the code (run.sh semgrep) leaves no code unscanned: after the opening tag, comments and the MOODLE_INTERNAL
// check, every statement must be $string['key'] = <string literal(s), concatenated>;.
// Usage: php lang-check.php <lang dir>. Exit 1 on anything else.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

$dir = $argv[1] ?? '';
$bad = 0;
$files = glob(rtrim($dir, '/') . '/*/*.php') ?: [];
if ($files === []) {
    echo "lang-check: no language files under $dir\n";
    exit(1);
}
foreach ($files as $file) {
    $tokens = token_get_all((string) file_get_contents($file));
    $statement = [];
    foreach ($tokens as $token) {
        $id = is_array($token) ? $token[0] : null;
        if (in_array($id, [T_OPEN_TAG, T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) {
            continue;
        }
        $statement[] = is_array($token) ? [token_name($token[0]), $token[1]] : [$token, $token];
        if ($token === ';') {
            $kinds = array_column($statement, 0);
            $texts = array_column($statement, 1);
            $text = implode('', $texts);
            $isguard = $text === "defined('MOODLE_INTERNAL')||die();";
            $isstring = count($kinds) >= 7 && $texts[0] === '$string' && $kinds[1] === '['
                && $kinds[2] === 'T_CONSTANT_ENCAPSED_STRING' && $kinds[3] === ']' && $kinds[4] === '=';
            if ($isstring) {
                foreach (array_slice($kinds, 5, -1) as $k) {
                    if (!in_array($k, ['T_CONSTANT_ENCAPSED_STRING', '.'], true)) {
                        $isstring = false;
                    }
                }
            }
            if (!$isguard && !$isstring) {
                printf("%s: not a string assignment: %s\n", $file, substr($text, 0, 120));
                $bad++;
            }
            $statement = [];
        }
    }
    if ($statement !== []) {
        printf("%s: trailing code\n", $file);
        $bad++;
    }
}
printf("lang-check: %d files, %d statements that are not string assignments\n", count($files), $bad);
exit($bad === 0 ? 0 : 1);
