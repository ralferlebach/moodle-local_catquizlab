#!/usr/bin/env bash
# Static analysis of local_catquizlab (#190 AK01): run.sh fixtures|phpstan|psalm|taint|semgrep|all
# Fails on any finding: no baseline, no lowered level. Narrow, justified exceptions live in the configuration
# files next to this script, each with its reason.
# Environment: MOODLE_ROOT (Moodle code root with vendor/), PLUGIN_DIR (the plugin inside it), PHPSTAN_MOODLE_DIR
# (phpstan-moodle at its pinned tag), SA_TOOLS (directory holding phpstan.phar and psalm.phar), SA_OUT (reports),
# SEMGREP (semgrep binary), SEMGREP_RULES (checkout of semgrep-rules at its pinned commit).
set -euo pipefail
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
: "${MOODLE_ROOT:?}" "${PLUGIN_DIR:?}" "${PHPSTAN_MOODLE_DIR:?}" "${SA_TOOLS:?}" "${SA_OUT:?}"
mkdir -p "$SA_OUT"
tmp="${SA_TMP:-$SA_OUT/tmp}"
mkdir -p "$tmp"
export MOODLE_ROOT PLUGIN_DIR PHPSTAN_MOODLE_DIR
export PHPSTAN_TMP="$tmp/phpstan"

# #190 AK04: every report is written fresh by this run (an old one left from an earlier run is removed first), and
# every tool's exit status is kept and checked against its report: a crash, a timeout or a configuration error is no
# pass, whatever report lies there. tool_rc <name> <command...>: runs it, keeps its status in $SA_OUT/<name>.rc.
fresh() {
    rm -f -- "$@"
}
tool_rc() {
    local name="$1" rc=0
    shift
    "$@" || rc=$?
    echo "$rc" > "$SA_OUT/$name.rc"
    return 0
}

# Fails on any finding, and when PHPStan did not finish: exit status 0 with a clean report, 1 with findings in it;
# any other status (a crash, memory, a configuration error), no report or one that does not fit is no pass.
run_phpstan() {
    fresh "$SA_OUT/phpstan.json" "$SA_OUT/phpstan.txt" "$SA_OUT/phpstan.stderr" "$SA_OUT/phpstan.rc"
    tool_rc phpstan php -d memory_limit=4G "$SA_TOOLS/phpstan.phar" analyse --no-progress \
        --configuration="$here/phpstan.neon" --autoload-file="$here/autoload-phpstan-moodle.php" \
        --error-format=json > "$SA_OUT/phpstan.json" 2> "$SA_OUT/phpstan.stderr"
    # The same result for people, from PHPStan's result cache.
    php -d memory_limit=4G "$SA_TOOLS/phpstan.phar" analyse --no-progress --configuration="$here/phpstan.neon" \
        --autoload-file="$here/autoload-phpstan-moodle.php" \
        --error-format=table > "$SA_OUT/phpstan.txt" 2>&1 || true
    php -r '$r = json_decode((string) @file_get_contents($argv[1]), true); $rc = trim((string) @file_get_contents($argv[2]));
        if (!is_array($r) || !is_int($r["totals"]["errors"] ?? null) || !is_int($r["totals"]["file_errors"] ?? null)
                || !is_array($r["files"] ?? null) || !is_array($r["errors"] ?? null)) {
            fwrite(STDERR, "phpstan: no valid report - PHPStan did not finish (exit status $rc)\n"); exit(1);
        }
        $n = $r["totals"]["file_errors"] + $r["totals"]["errors"];
        printf("phpstan: %d findings, %d errors (exit status %s)\n", $r["totals"]["file_errors"], $r["totals"]["errors"], $rc);
        if (!in_array($rc, ["0", "1"], true) || ($rc === "0") !== ($n === 0)) {
            fwrite(STDERR, "phpstan: exit status $rc does not fit a report with $n finding(s)\n"); exit(1);
        }
        exit($n === 0 ? 0 : 1);' "$SA_OUT/phpstan.json" "$SA_OUT/phpstan.rc"
}

# psalm_config normal|taint: psalm.xml with its paths; the taint run adds the taint model of Moodle's APIs
# (moodle-taint.phpstub) and the plugin for the safe PARAM_ types (MoodleParamTaintPlugin.php).
psalm_config() {
    local stub='' plugin=''
    if [ "$1" = taint ]; then
        stub="        <file name=\"$here/moodle-taint.phpstub\" />"$'\n'
        plugin="        <plugin filename=\"$here/MoodleParamTaintPlugin.php\" />"$'\n'
    fi
    php "$here/gen-psalm-stubs.php" "$tmp/moodle-aliases.php" "$tmp/stubs.xml" > "$SA_OUT/psalm-stubs.txt"
    php -r '$x = file_get_contents($argv[1]); $x = strtr($x, ["@CONFIGDIR@" => $argv[2], "@TMPDIR@" => $argv[3],
        "@STUBLIST@" => file_get_contents($argv[4]), "@TAINTSTUB@" => $argv[6], "@TAINTPLUGIN@" => $argv[7],
        "@PLUGINDIR@" => rtrim($argv[8], "/")]);
        file_put_contents($argv[5], $x);' \
        "$here/psalm.xml" "$here" "$tmp" "$tmp/stubs.xml" "$tmp/psalm-$1.xml" "$stub" "$plugin" "$PLUGIN_DIR"
}

# Psalm also analyses the Moodle core files a CLI script includes (config.php, lib/setup.php); their findings are not
# this plugin's and are listed apart (psalm-report.php). The step fails on any finding in the plugin's own files, or
# when Psalm did not finish.
run_psalm() {
    psalm_config normal
    fresh "$SA_OUT/psalm.json" "$SA_OUT/psalm.txt" "$SA_OUT/psalm.rc"
    (cd "$PLUGIN_DIR" && tool_rc psalm php -d memory_limit=4G "$SA_TOOLS/psalm.phar" --config="$tmp/psalm-normal.xml" \
        --root="$PLUGIN_DIR" --threads=2 --no-progress --no-cache --show-info=false --report="$SA_OUT/psalm.json" \
        --output-format=text) > "$SA_OUT/psalm.txt" 2>&1
    php "$here/psalm-report.php" "$SA_OUT/psalm.json" "$PLUGIN_DIR" --rc="$(cat "$SA_OUT/psalm.rc")" \
        > "$SA_OUT/psalm-summary.txt"
}

run_taint() {
    psalm_config taint
    fresh "$SA_OUT/psalm-taint.json" "$SA_OUT/psalm-taint.sarif" "$SA_OUT/psalm-taint.txt" "$SA_OUT/psalm-taint.rc"
    (cd "$PLUGIN_DIR" && tool_rc psalm-taint php -d memory_limit=4G "$SA_TOOLS/psalm.phar" \
        --config="$tmp/psalm-taint.xml" --root="$PLUGIN_DIR" --taint-analysis --threads=1 --no-progress --no-cache \
        --report="$SA_OUT/psalm-taint.json" --report="$SA_OUT/psalm-taint.sarif" --output-format=text) \
        > "$SA_OUT/psalm-taint.txt" 2>&1
    php "$here/psalm-report.php" "$SA_OUT/psalm-taint.json" "$PLUGIN_DIR" --rc="$(cat "$SA_OUT/psalm-taint.rc")" \
        > "$SA_OUT/psalm-taint-summary.txt"
}

# Fails on a finding not listed in semgrep-exceptions.json, on a listed exception that no longer matches, and on any
# scan error (a timeout or a file Semgrep could not parse is no pass: --strict, and semgrep-report.php reads them).
# The language packs (lang/) are scanned apart, for secrets and the plugin's own rules: they hold nothing but string
# assignments (checked here first), on which the registry's PHP data-flow rules time out without anything to find.
run_semgrep() {
    : "${SEMGREP:?}" "${SEMGREP_RULES:?}"
    fresh "$SA_OUT/semgrep-code.json" "$SA_OUT/semgrep-lang.json" "$SA_OUT/semgrep-code.rc" "$SA_OUT/semgrep-lang.rc"
    if ! php "$here/lang-check.php" "$PLUGIN_DIR/lang" > "$SA_OUT/semgrep-langcheck.txt"; then
        cat "$SA_OUT/semgrep-langcheck.txt" >&2
        return 1
    fi
    # Without --error a scan ends 0 with findings in its report; --strict makes a scan error a nonzero status.
    tool_rc semgrep-code "$SEMGREP" scan --metrics=off --disable-version-check --quiet --strict --timeout 120 \
        --timeout-threshold 0 \
        --config "$SEMGREP_RULES/php" --config "$SEMGREP_RULES/javascript" --config "$SEMGREP_RULES/python" \
        --config "$SEMGREP_RULES/generic/secrets" --config "$here/semgrep-moodle.yml" \
        --exclude node_modules --exclude 'amd/build' --exclude vendor --exclude .github --exclude lang \
        --json --output "$SA_OUT/semgrep-code.json" "$PLUGIN_DIR"
    tool_rc semgrep-lang "$SEMGREP" scan --metrics=off --disable-version-check --quiet --strict --timeout 120 \
        --timeout-threshold 0 \
        --config "$SEMGREP_RULES/generic/secrets" --config "$here/semgrep-moodle.yml" \
        --json --output "$SA_OUT/semgrep-lang.json" "$PLUGIN_DIR/lang"
    local src
    for src in code lang; do
        if [ "$(cat "$SA_OUT/semgrep-$src.rc")" != 0 ]; then
            echo "semgrep: the $src scan ended with exit status $(cat "$SA_OUT/semgrep-$src.rc")" \
                | tee "$SA_OUT/semgrep-summary.txt" >&2
            return 1
        fi
    done
    php "$here/semgrep-report.php" "$SA_OUT/semgrep-code.json,$SA_OUT/semgrep-lang.json" "$PLUGIN_DIR" \
        "$here/semgrep-exceptions.json" > "$SA_OUT/semgrep-summary.txt"
}

# The analysers against the fixtures (#190 DoD01): unsafe variants must be found, safe ones must stay clean.
run_fixtures() {
    local fx="$here/fixtures" ftmp="$tmp/fixtures" frc=0
    mkdir -p "$ftmp"
    psalm_config taint
    # One run per fixture (fixture-check.php says why), each in a directory of its own.
    local f name
    for f in "$fx"/taint/*.php; do
        name="$(basename "$f" .php)"
        mkdir -p "$ftmp/taint/$name"
        cp "$f" "$ftmp/taint/$name/"
        (cd "$ftmp/taint/$name" && php -d memory_limit=4G "$SA_TOOLS/psalm.phar" --config="$tmp/psalm-taint.xml" \
            --root="$ftmp/taint/$name" --taint-analysis --threads=1 --no-progress --no-cache \
            --report="$ftmp/taint/$name.json" --output-format=text) > "$ftmp/taint/$name.txt" 2>&1 || true
    done
    php "$here/fixture-check.php" psalm "$ftmp/taint" "$fx/taint" | tee "$SA_OUT/fixtures-psalm-taint.txt" || frc=1
    if [ -n "${SEMGREP:-}" ]; then
        "$SEMGREP" scan --metrics=off --disable-version-check --quiet --no-git-ignore \
            --config "$here/semgrep-moodle.yml" --json --output "$ftmp/semgrep.json" "$fx/semgrep" || true
        php "$here/fixture-check.php" semgrep "$ftmp/semgrep.json" "$fx/semgrep" | tee "$SA_OUT/fixtures-semgrep.txt" \
            || frc=1
    else
        echo "fixtures: SEMGREP not set" >&2
        frc=1
    fi
    return "$frc"
}

# Why a step failed, in the job's log and not only in the report artifact (2026120900, re-audit 0.8.0: the taint step of
# CI 48176487119 failed with no reason in the log): the head of its summary and the tool's exit status.
show_reason() {
    local step="$1" file
    case "$step" in
        phpstan) file="$SA_OUT/phpstan.txt" ;;
        psalm) file="$SA_OUT/psalm-summary.txt" ;;
        taint) file="$SA_OUT/psalm-taint-summary.txt" ;;
        semgrep) file="$SA_OUT/semgrep-summary.txt" ;;
        *) file="" ;;
    esac
    {
        echo "static analysis: $step failed (tool exit status: $(cat "$SA_OUT/${step/taint/psalm-taint}.rc" 2>/dev/null \
            || echo none))"
        if [ -n "$file" ] && [ -s "$file" ]; then
            head -n 40 "$file" | sed "s/^/  $step: /"
        fi
    } >&2
}

rc=0
case "${1:-all}" in
    phpstan|psalm|taint|semgrep|fixtures)
        "run_$1" || { rc=$?; show_reason "$1"; }
        ;;
    all)
        for step in fixtures phpstan psalm taint semgrep; do
            "run_$step" || { show_reason "$step"; rc=1; }
        done
        ;;
    *) echo "usage: run.sh fixtures|phpstan|psalm|taint|semgrep|all" >&2; exit 2 ;;
esac
exit "$rc"
