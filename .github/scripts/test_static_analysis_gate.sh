#!/usr/bin/env bash
# The static analysis gate fails closed (#190 AK04, DoD02): synthetic failures, no Moodle, no real analyser.
#
#     bash .github/scripts/test_static_analysis_gate.sh
#
# Each case runs a part of .github/static-analysis/ (run.sh, psalm-report.php, fixture-check.php) against stand-ins:
# a missing or empty report, a tool that fails, a tool that exits 0 but leaves no report or reports its own errors, a
# finding in the plugin, a fixture whose expected finding is missing, a finding outside the fixtures. Every unsafe
# case must end nonzero and every clean one zero; one wrong verdict fails this test. Runs in the gate-selftest job.
set -uo pipefail
here="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
sa="$here/static-analysis"
work="$(mktemp -d)"
trap 'rm -rf -- "${work:?}"' EXIT
failed=0
cases=0

expect() { # expected-rc(0|nonzero) description command...
    local want="$1" what="$2" rc
    shift 2
    cases=$((cases + 1))
    "$@" > "$work/out.txt" 2>&1
    rc=$?
    if { [ "$want" = 0 ] && [ "$rc" -eq 0 ]; } || { [ "$want" = nonzero ] && [ "$rc" -ne 0 ]; }; then
        printf 'PASS  %-78s rc=%s\n' "$what" "$rc"
    else
        printf 'FAIL  %-78s rc=%s, expected %s\n' "$what" "$rc" "$want"
        sed 's/^/      | /' "$work/out.txt" | head -20
        failed=$((failed + 1))
    fi
}

plugin="$work/moodle/local/catquizlab"
mkdir -p "$plugin/classes" "$work/moodle/lib"
echo '<?php' > "$plugin/classes/x.php"

# --- psalm-report.php ------------------------------------------------------------------------------------------
echo '[]' > "$work/psalm-clean.json"
printf '[{"severity":"error","type":"InvalidArgument","file_path":"%s/classes/x.php","line_from":1,"message":"m"}]' \
    "$plugin" > "$work/psalm-own.json"
printf '[{"severity":"error","type":"InvalidGlobal","file_path":"%s/moodle/lib/setup.php","line_from":1,"message":"m"}]' \
    "$work" > "$work/psalm-core.json"
printf '[{"severity":"info","type":"MixedAssignment","file_path":"%s/classes/x.php","line_from":1,"message":"m"}]' \
    "$plugin" > "$work/psalm-info.json"
: > "$work/psalm-empty.json"
expect nonzero "psalm-report: no report (Psalm did not finish)" php "$sa/psalm-report.php" "$work/none.json" "$plugin"
expect nonzero "psalm-report: an empty file instead of a report" php "$sa/psalm-report.php" "$work/psalm-empty.json" "$plugin"
expect nonzero "psalm-report: a finding in the plugin" php "$sa/psalm-report.php" "$work/psalm-own.json" "$plugin"
expect 0 "psalm-report: a clean report" php "$sa/psalm-report.php" "$work/psalm-clean.json" "$plugin"
expect 0 "psalm-report: a finding in a Moodle core file only (listed, not the plugin's)" \
    php "$sa/psalm-report.php" "$work/psalm-core.json" "$plugin"
expect 0 "psalm-report: an info-level note only" php "$sa/psalm-report.php" "$work/psalm-info.json" "$plugin"

# --- fixture-check.php ---------------------------------------------------------------------------------------------
fx="$work/fx"
mkdir -p "$fx/taint" "$fx/taint-reports" "$fx/semgrep"
printf '<?php\n// Expected: TaintedSql\n' > "$fx/taint/unsafe_a.php"
printf '<?php\n// Expected: no finding\n' > "$fx/taint/safe_b.php"
report_for() { # fixture type|"" -> its report
    local name="$1" type="$2"
    if [ -n "$type" ]; then
        printf '[{"severity":"error","type":"%s","file_path":"/copy/%s.php"}]' "$type" "$name" > "$fx/taint-reports/$name.json"
    else
        echo '[]' > "$fx/taint-reports/$name.json"
    fi
}
report_for unsafe_a TaintedSql
report_for safe_b ''
expect 0 "fixture-check psalm: the unsafe fixture found, the safe one clean" \
    php "$sa/fixture-check.php" psalm "$fx/taint-reports" "$fx/taint"
report_for unsafe_a ''
expect nonzero "fixture-check psalm: the unsafe fixture's finding missing" \
    php "$sa/fixture-check.php" psalm "$fx/taint-reports" "$fx/taint"
report_for unsafe_a TaintedSql
report_for safe_b TaintedHtml
expect nonzero "fixture-check psalm: a finding in the safe fixture" \
    php "$sa/fixture-check.php" psalm "$fx/taint-reports" "$fx/taint"
report_for safe_b ''
rm -f -- "$fx/taint-reports/safe_b.json"
expect nonzero "fixture-check psalm: one fixture's report missing (Psalm did not finish)" \
    php "$sa/fixture-check.php" psalm "$fx/taint-reports" "$fx/taint"
mkdir -p "$fx/none"
expect nonzero "fixture-check psalm: no fixtures at all" php "$sa/fixture-check.php" psalm "$fx/taint-reports" "$fx/none"

printf '// Expected: js-dom-html-from-value\n' > "$fx/semgrep/unsafe.js"
printf '{"results":[{"path":"%s","check_id":"rules.js-dom-html-from-value"}],"errors":[]}' "$fx/semgrep/unsafe.js" \
    > "$fx/semgrep-ok.json"
printf '{"results":[{"path":"%s","check_id":"rules.js-dom-html-from-value"}],"errors":[{"type":"Timeout"}]}' \
    "$fx/semgrep/unsafe.js" > "$fx/semgrep-errors.json"
printf '{"results":[{"path":"%s","check_id":"rules.js-dom-html-from-value"},{"path":"%s/other.js","check_id":"x"}],"errors":[]}' \
    "$fx/semgrep/unsafe.js" "$work" > "$fx/semgrep-outside.json"
expect 0 "fixture-check semgrep: the expected rule found" php "$sa/fixture-check.php" semgrep "$fx/semgrep-ok.json" "$fx/semgrep"
expect nonzero "fixture-check semgrep: the scan reported errors (a timeout)" \
    php "$sa/fixture-check.php" semgrep "$fx/semgrep-errors.json" "$fx/semgrep"
expect nonzero "fixture-check semgrep: a finding outside the fixtures" \
    php "$sa/fixture-check.php" semgrep "$fx/semgrep-outside.json" "$fx/semgrep"
expect nonzero "fixture-check semgrep: no report" php "$sa/fixture-check.php" semgrep "$fx/none.json" "$fx/semgrep"

# --- run.sh with stand-in tools --------------------------------------------------------------------------------
tools="$work/tools"
mkdir -p "$tools"
env_ok=(MOODLE_ROOT="$work/moodle" PLUGIN_DIR="$plugin" PHPSTAN_MOODLE_DIR="$work/pm" SA_TOOLS="$tools"
    SA_OUT="$work/out")
expect nonzero "run.sh: an environment variable missing (SA_TOOLS)" \
    env -u SA_TOOLS MOODLE_ROOT="$work/moodle" PLUGIN_DIR="$plugin" PHPSTAN_MOODLE_DIR="$work/pm" SA_OUT="$work/out" \
    bash "$sa/run.sh" phpstan
expect nonzero "run.sh: an unknown step" env "${env_ok[@]}" bash "$sa/run.sh" nothing
printf '<?php\nfwrite(STDERR, "internal error\\n");\nexit(1);\n' > "$tools/phpstan.phar"
expect nonzero "run.sh phpstan: the analyser fails" env "${env_ok[@]}" bash "$sa/run.sh" phpstan
printf '<?php\nexit(0);\n' > "$tools/phpstan.phar"
expect nonzero "run.sh phpstan: the analyser exits 0 but writes no report" env "${env_ok[@]}" bash "$sa/run.sh" phpstan
# shellcheck disable=SC2016 # PHP code, written as it is
printf '<?php\nif (in_array("--error-format=json", $argv, true)) { echo json_encode(["totals" => ["errors" => 0, "file_errors" => 0], "files" => [], "errors" => []]); }\nexit(0);\n' \
    > "$tools/phpstan.phar"
expect 0 "run.sh phpstan: a clean report" env "${env_ok[@]}" bash "$sa/run.sh" phpstan
cat > "$tools/semgrep" <<'SH'
#!/usr/bin/env bash
# Stand-in: a scan that ends 0 but reports an error (a rule timed out) in its SARIF, as semgrep does without --strict.
out=''
while [ "$#" -gt 0 ]; do [ "$1" = --output ] && out="$2"; shift; done
cat > "$out" <<'JSON'
{"version":"2.1.0","runs":[{"tool":{"driver":{"name":"Semgrep OSS"}},"results":[],"invocations":[{"executionSuccessful":true,"toolExecutionNotifications":[{"level":"error","message":{"text":"Timeout when running php-ssrf on lang/en/local_catquizlab.php"}}]}]}]}
JSON
exit 0
SH
chmod +x "$tools/semgrep"
mkdir -p "$work/rules/php" "$work/rules/javascript" "$work/rules/generic/secrets"
expect nonzero "run.sh semgrep: the scan exits 0 with an error (timeout) in its report" \
    env "${env_ok[@]}" SEMGREP="$tools/semgrep" SEMGREP_RULES="$work/rules" bash "$sa/run.sh" semgrep
expect nonzero "run.sh semgrep: SEMGREP not set" env "${env_ok[@]}" SEMGREP_RULES="$work/rules" bash "$sa/run.sh" semgrep

echo "static analysis gate self-test: $cases cases, $failed wrong"
[ "$failed" -eq 0 ]
