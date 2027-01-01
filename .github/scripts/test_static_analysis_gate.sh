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
echo '<?php' > "$work/moodle/lib/setup.php"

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
# 0.8.0 (#190 AK04): the report's schema, its scope and Psalm's exit status.
printf '{"0":{"severity":"error","type":"T","file_path":"%s/classes/x.php","line_from":1,"message":"m"}}' "$plugin" \
    > "$work/psalm-object.json"
printf '[{"severity":"error","type":"InvalidArgument","line_from":1,"message":"m"}]' > "$work/psalm-nofile.json"
printf '[{"severity":"critical","type":"T","file_path":"%s/classes/x.php","line_from":1,"message":"m"}]' "$plugin" \
    > "$work/psalm-severity.json"
printf '[{"severity":"error","type":"T","file_path":"%s/classes/gone.php","line_from":1,"message":"m"}]' "$plugin" \
    > "$work/psalm-gone.json"
printf '[{"severity":"error","type":"T","file_path":"classes/x.php","line_from":1,"message":"m"}]' > "$work/psalm-relative.json"
expect nonzero "psalm-report: not a list of issues (an object)" php "$sa/psalm-report.php" "$work/psalm-object.json" "$plugin"
expect nonzero "psalm-report: an issue without its file (it would leave the plugin's scope)" \
    php "$sa/psalm-report.php" "$work/psalm-nofile.json" "$plugin"
expect nonzero "psalm-report: an issue of unknown severity" php "$sa/psalm-report.php" "$work/psalm-severity.json" "$plugin"
expect nonzero "psalm-report: an issue in a file that does not exist" php "$sa/psalm-report.php" "$work/psalm-gone.json" "$plugin"
expect nonzero "psalm-report: a plugin finding with a relative path is the plugin's" \
    php "$sa/psalm-report.php" "$work/psalm-relative.json" "$plugin"
expect nonzero "psalm-report: exit status 1 (crash) with a clean report" \
    php "$sa/psalm-report.php" "$work/psalm-clean.json" "$plugin" --rc=1
expect nonzero "psalm-report: exit status 255 (fatal error) with a clean report" \
    php "$sa/psalm-report.php" "$work/psalm-clean.json" "$plugin" --rc=255
expect nonzero "psalm-report: exit status 2 (issues found) but an empty report" \
    php "$sa/psalm-report.php" "$work/psalm-clean.json" "$plugin" --rc=2
expect nonzero "psalm-report: exit status 0 with an error-level issue of the plugin in the report" \
    php "$sa/psalm-report.php" "$work/psalm-own.json" "$plugin" --rc=0
# 2026120900: Psalm's exit status does not always count an issue outside the project (CI 48176487119, taint: exit 0 with a
# TaintedHtml in Moodle core); listed, not an inconsistency.
expect 0 "psalm-report: exit status 0 and a Moodle core finding only (as CI 48176487119)" \
    php "$sa/psalm-report.php" "$work/psalm-core.json" "$plugin" --rc=0
expect 0 "psalm-report: exit status 0 and a clean report" php "$sa/psalm-report.php" "$work/psalm-clean.json" "$plugin" --rc=0
expect 0 "psalm-report: exit status 2 and a Moodle core finding only" \
    php "$sa/psalm-report.php" "$work/psalm-core.json" "$plugin" --rc=2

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
# shellcheck disable=SC2016 # PHP code, written as it is
printf '<?php\nif (in_array("--error-format=json", $argv, true)) { echo json_encode(["totals" => ["errors" => 0, "file_errors" => 0], "files" => [], "errors" => []]); }\nexit(255);\n' \
    > "$tools/phpstan.phar"
expect nonzero "run.sh phpstan: a clean report but exit status 255 (crash)" env "${env_ok[@]}" bash "$sa/run.sh" phpstan
# shellcheck disable=SC2016 # PHP code, written as it is
printf '<?php\nif (in_array("--error-format=json", $argv, true)) { echo json_encode(["totals" => ["errors" => 0, "file_errors" => 0], "files" => [], "errors" => []]); }\nexit(1);\n' \
    > "$tools/phpstan.phar"
expect nonzero "run.sh phpstan: exit status 1 (findings) but a clean report" env "${env_ok[@]}" bash "$sa/run.sh" phpstan
# shellcheck disable=SC2016 # PHP code, written as it is
printf '<?php\nif (in_array("--error-format=json", $argv, true)) { echo json_encode(["totals" => ["errors" => 0, "file_errors" => 0]]); }\nexit(0);\n' \
    > "$tools/phpstan.phar"
expect nonzero "run.sh phpstan: a report without its files and errors" env "${env_ok[@]}" bash "$sa/run.sh" phpstan
# A clean report left from an earlier run, then a run that writes nothing: the old report does not count.
printf '<?php\nexit(0);\n' > "$tools/phpstan.phar"
mkdir -p "$work/out"
echo '{"totals":{"errors":0,"file_errors":0},"files":[],"errors":[]}' > "$work/out/phpstan.json"
expect nonzero "run.sh phpstan: an old clean report, the new run wrote none" env "${env_ok[@]}" bash "$sa/run.sh" phpstan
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
mkdir -p "$plugin/lang/en"
echo '<?php $string["pluginname"] = "x";' > "$plugin/lang/en/local_catquizlab.php"
cat > "$tools/semgrep" <<'SH'
#!/usr/bin/env bash
# Stand-in: a complete, clean report of every file it was given, then the exit status in $SEMGREP_STANDIN_RC.
out='' target=''
while [ "$#" -gt 0 ]; do case "$1" in --output) out="$2"; shift ;; -*) ;; *) target="$1" ;; esac; shift; done
files=$(find "$target" -name '*.php' -printf '"%p",' | sed 's/,$//')
echo "{\"results\":[],\"errors\":[],\"paths\":{\"scanned\":[$files]}}" > "$out"
exit "${SEMGREP_STANDIN_RC:-0}"
SH
chmod +x "$tools/semgrep"
expect nonzero "run.sh semgrep: a complete clean report but exit status 2 (scan error under --strict)" \
    env "${env_ok[@]}" SEMGREP="$tools/semgrep" SEMGREP_RULES="$work/rules" SEMGREP_STANDIN_RC=2 bash "$sa/run.sh" semgrep

# run.sh psalm and taint with a stand-in Psalm and a stand-in of phpstan-moodle's Moodle bootstrap (no Moodle here).
mkdir -p "$work/pm/src"
cat > "$work/pm/src/MoodleRootManager.php" <<'PHP'
<?php
namespace PhpstanMoodle;
// Stand-in: an empty class map and $CFG pointing at the synthetic Moodle root.
class MoodleRootManager {
    private string $root;
    public function __construct(string $root, bool $common) {
        $this->root = $root;
    }
    public function initialise(): void {
        if (!class_exists('\core_component', false)) {
            eval('class core_component { private static $classmap = []; private static $classmaprenames = []; }');
        }
        $GLOBALS['CFG'] = (object) ['dirroot' => $this->root, 'libdir' => $this->root . '/lib'];
    }
}
PHP
: > "$work/moodle/lib/accesslib.php"
cat > "$tools/psalm.phar" <<'PHP'
<?php
// Stand-in: writes $PSALM_STANDIN_REPORT (unless "none") to every --report=, then exits with $PSALM_STANDIN_RC.
$report = getenv('PSALM_STANDIN_REPORT') ?: 'none';
foreach ($argv as $arg) {
    if (strncmp($arg, '--report=', 9) === 0 && $report !== 'none' && substr($arg, -5) === '.json') {
        file_put_contents(substr($arg, 9), $report);
    }
}
exit((int) getenv('PSALM_STANDIN_RC'));
PHP
echo '[]' > "$work/out/psalm.json"
expect nonzero "run.sh psalm: an old clean report, the new run crashed and wrote none" \
    env "${env_ok[@]}" PSALM_STANDIN_REPORT=none PSALM_STANDIN_RC=0 bash "$sa/run.sh" psalm
expect nonzero "run.sh psalm: a clean report but exit status 1 (crash, configuration error)" \
    env "${env_ok[@]}" PSALM_STANDIN_REPORT='[]' PSALM_STANDIN_RC=1 bash "$sa/run.sh" psalm
expect nonzero "run.sh taint: exit status 2 (issues found) but an empty report" \
    env "${env_ok[@]}" PSALM_STANDIN_REPORT='[]' PSALM_STANDIN_RC=2 bash "$sa/run.sh" taint
expect 0 "run.sh psalm: a clean report and exit status 0" \
    env "${env_ok[@]}" PSALM_STANDIN_REPORT='[]' PSALM_STANDIN_RC=0 bash "$sa/run.sh" psalm

# --- semgrep-report.php -------------------------------------------------------------------------------------------
echo '{"exceptions":[]}' > "$work/no-exceptions.json"
printf '{"results":[],"errors":[],"paths":{"scanned":["%s/classes/x.php"]}}' "$plugin" > "$work/sg-complete.json"
printf '{"results":[],"errors":[],"paths":{"scanned":["%s/lang/en/local_catquizlab.php"]}}' "$plugin" > "$work/sg-lang.json"
printf '{"results":[],"errors":[]}' > "$work/sg-nopaths.json"
printf '{"results":[],"paths":{"scanned":["%s/classes/x.php"]}}' "$plugin" > "$work/sg-noerrors.json"
printf '{"results":[{"check_id":"r","path":"%s/classes/x.php","extra":{"lines":"x"}}],"errors":[],"paths":{"scanned":["%s/classes/x.php"]}}' \
    "$plugin" "$plugin" > "$work/sg-noline.json"
mkdir -p "$plugin/templates"
expect 0 "semgrep-report: complete, clean, every production file scanned" \
    php "$sa/semgrep-report.php" "$work/sg-complete.json,$work/sg-lang.json" "$plugin" "$work/no-exceptions.json"
echo '<div>{{x}}</div>' > "$plugin/templates/t.mustache"
expect nonzero "semgrep-report: a production file the scan did not read (a template)" \
    php "$sa/semgrep-report.php" "$work/sg-complete.json,$work/sg-lang.json" "$plugin" "$work/no-exceptions.json"
rm -f -- "$plugin/templates/t.mustache"
expect nonzero "semgrep-report: a report without its scanned paths" \
    php "$sa/semgrep-report.php" "$work/sg-nopaths.json,$work/sg-lang.json" "$plugin" "$work/no-exceptions.json"
expect nonzero "semgrep-report: a report without its errors list" \
    php "$sa/semgrep-report.php" "$work/sg-noerrors.json,$work/sg-lang.json" "$plugin" "$work/no-exceptions.json"
expect nonzero "semgrep-report: a result without its line" \
    php "$sa/semgrep-report.php" "$work/sg-noline.json,$work/sg-lang.json" "$plugin" "$work/no-exceptions.json"
mkdir -p "$plugin/tests"
echo '<?php' > "$plugin/tests/t_test.php"
expect 0 "semgrep-report: test code is left out on purpose, not missing" \
    php "$sa/semgrep-report.php" "$work/sg-complete.json,$work/sg-lang.json" "$plugin" "$work/no-exceptions.json"

echo "static analysis gate self-test: $cases cases, $failed wrong"
[ "$failed" -eq 0 ]
