#!/usr/bin/env bash
# Lokale Pflicht-QS von local_catquizlab: ein portabler, versionsloser Einstiegspunkt (Neustartauftrag 09.12.2026, §5).
#
# Ruft nur die vorhandenen Prüfwerkzeuge auf (moodle-plugin-ci wie in der CI, .github/static-analysis/run.sh, die
# Selbsttests unter .github/scripts, PHPUnit, actionlint, shellcheck). Keine eigene Prüflogik neben der CI; dieses Skript
# bündelt sie, bindet jedes Ergebnis an Toolversion, Scope, Freeze und Engine-Pins und entscheidet fail closed:
#
#   - Die Liste der erwarteten Prüfungen steht fest (EXPECTED unten). Gesamt-PASS nur, wenn jede erwartete Prüfung in
#     diesem Lauf PASS ist, gültig wiederverwendet wurde oder N/A mit Begründung ist. Eine fehlende Zeile, ein FAIL,
#     ein unerwarteter Skip, ein fehlender Report oder ein geänderter Freeze ergeben nie PASS.
#   - --only=a,b prüft nur Teile. Ohne --reuse ist das Ergebnis dann PARTIAL (Exit 3), nie PASS.
#   - --reuse=DIR übernimmt für nicht neu gelaufene Prüfungen die Zeile eines früheren Laufs, aber nur wenn dort PASS
#     oder begründetes N/A steht, ihr Scope-Hash (SHA-256 über die Dateien ihres Scopes) gleich ist und ihre
#     Toolangabe gleich ist. Sonst gilt sie als fehlend.
#   - Ein N/A setzt nur das Skript selbst, mit Grund (heute: grunt-yui ohne yui/-Verzeichnis). Ein nicht installierter
#     PHP-Kontext ist "lokal nicht geprüft" (Status EXTERN): kein PASS, die CI-Pflicht bleibt.
#
# Aufruf (alle Pfade über die Umgebung, keine Hostpfade im Skript):
#
#     QS_OUT=/pfad/ausgabe MOODLE=/pfad/moodle45 [MOODLE53=/pfad/moodle53] SA_TOOLS=/pfad/sa \
#         [ACTIONLINT=actionlint] [CHROME=/pfad/chrome] [QS_COVERAGE=1] \
#         [QS_PHPUNIT='pgsql=;mariadb=CQL_DB=mariadb'] bash tools/qs.sh [--only=a,b] [--reuse=DIR] [--list]
#
#   MOODLE    Moodle-Wurzel des ersten API-Kontexts (4.5) mit dem Plugin unter local/catquizlab und konfiguriertem
#             PHPUnit; dort laufen phpcs, PHPDoc, validate, mustache, grunt, PHPUnit und die statische Analyse 4.5.
#   MOODLE53  Moodle-Wurzel des zweiten API-Kontexts (5.3, public/-Layout, PHPUnit eingerichtet) für die statische Analyse
#             5.3 und die ganze PHPUnit-Suite unter 5.3 (phpunit-moodle53; bis 2026122301 lief sie nur in der CI, und ein
#             geänderter Rückgabewert von Moodle 5.3 fiel erst dort auf). Fehlt sie, sind beide EXTERN (kein PASS).
#   SA_TOOLS  Werkzeugverzeichnis aus .github/scripts/static-analysis-tools.sh (PHPStan, Psalm, Semgrep, Regeln).
#   QS_SYNC=1 kopiert vorher den Checkout dieses Skripts (ohne .git und Caches) nach MOODLE[53]/…/local/catquizlab.
#   QS_PHPUNIT Datenbanken der PHPUnit-Suite, "name=VAR=wert VAR2=wert;name2=…": je Eintrag ein vollständiger Lauf mit
#             diesen Umgebungsvariablen (Moodles config.php wählt daran die Test-Datenbank). Standard: nur "pgsql=".
#   QS_COVERAGE=1 schreibt im PHPUnit-Lauf auf Moodle 5.3 (pcov) den Clover-Report mit — in der Zelle, in der ihn auch
#             die Release-CI schreibt; ohne MOODLE53 im ersten Lauf — und prüft ihn mit coverage_check.py
#             (Scope, Commit, mindestens 90 % je ausgelieferter Schicht). Davor läuft tools/coverage/run.sh: eine
#             eigene Site mit Installation, allen Seiten, zwei echten Läufen, den Befehlen, Upgrade und Deinstallation
#             (etwa 45 min). Ihre Datenbank nennt QS_COVERAGE_DB. Ohne: coverage ist PARTIAL-relevant (fehlt).
#   QS_COVERAGE_DB  Datenbankserver dieser Site, "DB=pgsql DBPORT=5432 DBUSER=… DBPASS=…": legt eigene Datenbanken an und
#             entfernt sie wieder.
#
# Ausgabe in QS_OUT: matrix.tsv (je Prüfung Tool/Version, Scope, Scope-Hash, Status, Exit, Sekunden, Grund, Rohlog,
# Herkunft), ein Rohlog je Prüfung, freeze-before.txt/freeze-after.txt, versions.txt (Server, Werkzeuge, Engine-Pins),
# status.txt. Exit 0 = PASS, 1 = FAIL, 3 = PARTIAL (unvollständig), 2 = Aufruffehler.
set -u

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
QS_OUT=${QS_OUT:-}
MOODLE=${MOODLE:-}
MOODLE53=${MOODLE53:-}
SA_TOOLS=${SA_TOOLS:-}
ACTIONLINT=${ACTIONLINT:-actionlint}
CHROME=${CHROME:-}
QS_PHPUNIT=${QS_PHPUNIT:-pgsql=}
QS_COVERAGE=${QS_COVERAGE:-0}
QS_COVERAGE_DB=${QS_COVERAGE_DB:-}
ONLY=""
REUSE=""
LIST=0
SELFTEST=0
for a in "$@"; do
    case "$a" in
        --only=*) ONLY=",${a#--only=}," ;;
        --reuse=*) REUSE="${a#--reuse=}" ;;
        --list) LIST=1 ;;
        --selftest) SELFTEST=1 ;;
        *) echo "unbekannte Option: $a" >&2; exit 2 ;;
    esac
done

# The expected checks, in the order they run (fast and static first). Every one must end PASS, reused PASS or N/A with
# a reason for an overall PASS. "phpunit-<db>" rows follow QS_PHPUNIT.
EXPECTED=(php-syntax-8.2 php-syntax-8.3 php-syntax-8.4 phpcs phpdoc validate savepoints xmldb mustache grunt grunt-yui
    node-syntax worker-runtime worker-unit actionlint shell handover python-selftests gate-selftests qs-selftest static-analysis-4.5
    static-analysis-5.3)
IFS=';' read -r -a PHPUNIT_DBS <<< "$QS_PHPUNIT"
for entry in "${PHPUNIT_DBS[@]}"; do
    [ -n "$entry" ] && EXPECTED+=("phpunit-${entry%%=*}")
done
EXPECTED+=(phpunit-moodle53 coverage)

if [ "$LIST" = 1 ]; then
    printf '%s\n' "${EXPECTED[@]}"
    exit 0
fi

# Scope of a check: the plugin files its result depends on (paths relative to the plugin, git pathspec globs). A reused
# result is valid only while the SHA-256 over these files is the same.
scope_of() {
    case "$1" in
        php-syntax-*|phpcs|phpdoc) echo "*.php phpcs.xml .phpcsignore" ;;
        validate|savepoints|xmldb) echo "version.php db lang *.php" ;;
        mustache) echo "templates" ;;
        grunt|grunt-yui) echo "amd styles.css tests/behat yui templates" ;;
        node-syntax) echo "worker amd/src tests/playwright" ;;
        worker-unit) echo "worker amd/src tools/coverage/js.py .gitattributes" ;;
        worker-runtime) echo "worker/package.json worker/package-lock.json classes/local/runtime_generation.php" ;;
        actionlint) echo ".github/workflows" ;;
        shell) echo "cli .github/scripts .github/static-analysis tools" ;;
        python-selftests) echo ".github cli/clara_bench.py cli/clara_reference.py cli/load_step_verdict.py tests/fixtures" ;;
        gate-selftests) echo ".github" ;;
        handover) echo "." ;;
        qs-selftest) echo "tools/qs.sh" ;;
        static-analysis-*) echo "*.php classes cli db lang templates amd .github/static-analysis .github/scripts version.php" ;;
        phpunit-*) echo ". :!docs :!.github :!tools :!README.md :!CHANGELOG.md :!makefile" ;;
        coverage) echo ". :!docs :!README.md :!CHANGELOG.md :!makefile" ;;
        *) echo "." ;;
    esac
}

# The plugin as tested: the copy inside MOODLE when there is one, else this checkout.
PLUGIN="$HERE"
if [ -n "$MOODLE" ] && [ -d "$MOODLE/local/catquizlab" ]; then
    PLUGIN="$MOODLE/local/catquizlab"
fi

plugin_files() { # NUL-separated list of the plugin's files below the given pathspecs (git-like matching, no git needed)
    (cd "$PLUGIN" && python3 -I - "$@" <<'EOF'
import fnmatch, os, sys
inc = [p for p in sys.argv[1:] if not p.startswith(':!')]
exc = [p[2:] for p in sys.argv[1:] if p.startswith(':!')]
skip = {'.git', 'node_modules', '__pycache__', '.pytest_cache'}
out = []
for root, dirs, files in os.walk('.'):
    dirs[:] = [d for d in dirs if d not in skip]
    for f in files:
        rel = os.path.relpath(os.path.join(root, f), '.')
        def hit(pats):
            for p in pats:
                if p == '.' or rel == p or rel.startswith(p.rstrip('/') + '/') or fnmatch.fnmatch(rel, p):
                    return True
            return False
        if hit(inc) and not hit(exc):
            out.append(rel)
for rel in sorted(out):
    sys.stdout.write(rel + '\0')
EOF
    )
}

scope_hash() { # sha256 over "sha256  path" of the scope's files, sorted by path
    local -a specs
    read -r -a specs <<< "$(scope_of "$1")"
    (cd "$PLUGIN" && plugin_files "${specs[@]}" | xargs -0 -r sha256sum) | sha256sum | cut -d' ' -f1
}

freeze() { # SHA-256 over the sha256sum list of every file of the plugin (./-paths, LC_ALL=C order), as in earlier freezes
    (cd "$PLUGIN" && find . -type f ! -path './.git' ! -path './.git/*' ! -path '*/__pycache__/*' ! -path '*/.pytest_cache/*' \
        ! -path './worker/node_modules/*' ! -path '*/node_modules/*' | LC_ALL=C sort | xargs -d '\n' sha256sum) > "$1"
    sha256sum "$1" | cut -d' ' -f1
}

selected() { [ -z "$ONLY" ] || [ "${ONLY#*,"$1",}" != "$ONLY" ]; }

row() { # NAME TOOL SCOPE STATUS EXIT SECONDS REASON LOG ORIGIN
    printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$1" "$2" "$(scope_of "$1")" "$(scope_hash "$1")" "$4" "$5" \
        "$6" "$7" "$8" "$9" >> "$MATRIX"
    echo "$1: $4 (exit $5, $6 s)${7:+ - $7}"
}

# run NAME TOOL -- command...: PASS when the command exits 0.
run() {
    local name="$1" tool="$2" start rc
    shift 3
    selected "$name" || return 0
    start=$(date +%s)
    ( "$@" ) > "$QS_OUT/$name.log" 2>&1
    rc=$?
    row "$name" "$tool" "" "$([ "$rc" = 0 ] && echo PASS || echo FAIL)" "$rc" "$(( $(date +%s) - start ))" "" \
        "$name.log" "run"
}
na() { selected "$1" && row "$1" "$2" "" "N/A" "-" "0" "$3" "-" "run"; }
extern() { selected "$1" && row "$1" "$2" "" "EXTERN" "-" "0" "$3" "-" "run"; }

# PHPDoc fails open when moodle-plugin-ci cannot reach Moodle: it must have said what it ran, and list nothing.
phpdoc_checked() {
    (cd "$MOODLE" && moodle-plugin-ci phpdoc --max-warnings 0 local/catquizlab) > "$1" 2>&1
    local rc=$?
    grep -q 'RUN  Moodle PHPDoc Checker on local_catquizlab' "$1" || { echo "qs: the checker did not run" >> "$1"; return 2; }
    if grep -q 'Line [0-9]' "$1"; then echo "qs: findings listed" >> "$1"; return 1; fi
    return "$rc"
}

# A JUnit report that exists, ran tests and has no failure, error or skip.
junit_clean() {
    python3 -I - "$1" <<'EOF'
import sys, xml.etree.ElementTree as ET
try:
    r = ET.parse(sys.argv[1]).getroot()
except Exception as e:
    print('qs: junit report missing or unreadable:', e); sys.exit(1)
s = r if r.tag == 'testsuite' else r.find('testsuite')
a = {k: int(float(s.get(k, 0))) for k in ('tests', 'failures', 'errors', 'skipped', 'assertions')}
print('qs: junit', a)
sys.exit(0 if a['tests'] > 0 and a['failures'] == 0 and a['errors'] == 0 and a['skipped'] == 0 else 1)
EOF
}

# The overall decision over a matrix: every expected check present once, PASS or N/A with a reason.
decide() { # MATRIX FREEZE_BEFORE FREEZE_AFTER -> prints status lines, returns 0 PASS, 1 FAIL, 3 PARTIAL
    python3 -I - "$1" "$2" "$3" "${EXPECTED[@]}" <<'EOF'
import sys
matrix, f1, f2, expected = sys.argv[1], sys.argv[2], sys.argv[3], sys.argv[4:]
rows = {}
dup = []
for i, line in enumerate(open(matrix, encoding='utf-8')):
    if i == 0:
        continue
    c = line.rstrip('\n').split('\t')
    if c[0] in rows:
        dup.append(c[0])
    rows[c[0]] = c
fail = [n for n, c in rows.items() if c[4] == 'FAIL']
noreason = [n for n, c in rows.items() if c[4] == 'N/A' and not c[7].strip()]
missing = [n for n in expected if n not in rows]
extern = [n for n, c in rows.items() if c[4] == 'EXTERN']
unknown = [n for n, c in rows.items() if c[4] not in ('PASS', 'FAIL', 'N/A', 'EXTERN')]
reused = [n for n, c in rows.items() if c[9].startswith('reuse')]
print(f'freeze: {f1}')
print('freeze unchanged while QS ran: ' + ('yes' if f1 == f2 else f'NO ({f2})'))
print(f'expected: {len(expected)}, rows: {len(rows)}, reused: {len(reused)} {reused if reused else ""}'.rstrip())
print(f'FAIL: {fail}  N/A without reason: {noreason}  missing: {missing}  EXTERN (lokal nicht geprüft): {extern}  '
      f'unknown status: {unknown}  duplicate: {dup}')
if fail or noreason or unknown or dup or f1 != f2:
    print('status: FAIL'); sys.exit(1)
if missing or extern:
    print('status: PARTIAL'); sys.exit(3)
print('status: PASS'); sys.exit(0)
EOF
}

[ -n "$QS_OUT" ] || { echo "QS_OUT: Ausgabeverzeichnis nötig" >&2; exit 2; }

if [ "$SELFTEST" = 1 ]; then
    # The runner's own guards, on synthetic matrices: a partial, a missing row, an N/A without reason, an EXTERN, a
    # FAIL and a moved freeze are never PASS; the PHPDoc guard; a reuse with another scope hash is refused.
    t="$QS_OUT"; mkdir -p "$t"; MATRIX="$t/m.tsv"
    EXPECTED=(a b)
    hdr() { printf 'check\ttool\tscope\tscopehash\tstatus\texit\tseconds\treason\tlog\torigin\n' > "$MATRIX"; }
    line() { printf '%s\ttool\t.\th\t%s\t0\t0\t%s\t-\t%s\n' "$1" "$2" "${3:-}" "${4:-run}" >> "$MATRIX"; }
    rcs=""
    hdr; line a PASS; line b PASS;                 decide "$MATRIX" x x >/dev/null; rcs="$rcs all-pass=$?"
    hdr; line a PASS;                              decide "$MATRIX" x x >/dev/null; rcs="$rcs missing=$?"
    hdr; line a PASS; line b 'N/A';                decide "$MATRIX" x x >/dev/null; rcs="$rcs na-noreason=$?"
    hdr; line a PASS; line b 'N/A' 'no yui/';      decide "$MATRIX" x x >/dev/null; rcs="$rcs na-reason=$?"
    hdr; line a PASS; line b EXTERN 'no php';      decide "$MATRIX" x x >/dev/null; rcs="$rcs extern=$?"
    hdr; line a PASS; line b FAIL;                 decide "$MATRIX" x x >/dev/null; rcs="$rcs fail=$?"
    hdr; line a PASS; line b PASS;                 decide "$MATRIX" x y >/dev/null; rcs="$rcs freeze=$?"
    hdr; line a PASS; line b SKIPPED;              decide "$MATRIX" x x >/dev/null; rcs="$rcs skip=$?"
    hdr; line a PASS; line a PASS; line b PASS;    decide "$MATRIX" x x >/dev/null; rcs="$rcs dup=$?"
    moodle-plugin-ci() { echo "nothing"; return 0; }
    MOODLE=/; phpdoc_checked "$t/p1.log"; rcs="$rcs phpdoc-notrun=$?"
    moodle-plugin-ci() { echo " RUN  Moodle PHPDoc Checker on local_catquizlab"; echo "    Line 7: Phpdocs incomplete"; return 0; }
    phpdoc_checked "$t/p2.log"; rcs="$rcs phpdoc-finding=$?"
    unset -f moodle-plugin-ci
    printf '<testsuites><testsuite tests="3" failures="0" errors="0" skipped="1" assertions="3"/></testsuites>' > "$t/j.xml"
    junit_clean "$t/j.xml" >/dev/null; rcs="$rcs junit-skip=$?"
    junit_clean "$t/none.xml" >/dev/null; rcs="$rcs junit-missing=$?"
    want=" all-pass=0 missing=3 na-noreason=1 na-reason=0 extern=3 fail=1 freeze=1 skip=1 dup=1 phpdoc-notrun=2"
    want="$want phpdoc-finding=1 junit-skip=1 junit-missing=1"
    echo "selftest:$rcs"
    echo "want:    $want"
    [ "$rcs" = "$want" ]
    exit $?
fi

[ -n "$MOODLE" ] && [ -f "$MOODLE/config.php" ] || { echo "MOODLE: Moodle-Wurzel mit config.php nötig" >&2; exit 2; }
command -v moodle-plugin-ci >/dev/null || { echo "moodle-plugin-ci nicht im PATH" >&2; exit 2; }
mkdir -p "$QS_OUT"
QS_OUT="$(cd "$QS_OUT" && pwd)"
MATRIX="$QS_OUT/matrix.tsv"

if [ "${QS_SYNC:-0}" = 1 ]; then
    rsync -a --delete --exclude .git --exclude node_modules --exclude __pycache__ --exclude .pytest_cache "$HERE/" "$MOODLE/local/catquizlab/"
    if [ -n "$MOODLE53" ]; then
        rsync -a --delete --exclude .git --exclude node_modules --exclude __pycache__ --exclude .pytest_cache "$HERE/" \
            "$MOODLE53/public/local/catquizlab/"
    fi
fi

# moodle-plugin-ci looks for ./moodle unless told otherwise: Moodle-bound checks get --moodle and run from its parent.
# The HTML validator of the Mustache lint runs without JAVA_TOOL_OPTIONS ("Picked up ..." on stderr breaks its JSON).
cd "$(dirname "$MOODLE")" || exit 2

printf 'check\ttool/version\tscope\tscopehash\tstatus\texit\tseconds\treason\tlog\torigin\n' > "$MATRIX"
F1=$(freeze "$QS_OUT/freeze-before.txt")
echo "freeze before: $F1"
TREE=""
if git -C "$HERE" rev-parse HEAD >/dev/null 2>&1; then
    TREE="commit $(git -C "$HERE" rev-parse HEAD), tree $(git -C "$HERE" rev-parse 'HEAD^{tree}'), worktree $(
        [ -z "$(git -C "$HERE" status --porcelain)" ] && echo clean || echo DIRTY)"
fi

MPCIV="moodle-plugin-ci $(moodle-plugin-ci --version 2>/dev/null | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -1)"
MPCIDIR="$(dirname "$(dirname "$(readlink -f "$(command -v moodle-plugin-ci)")")")"
pkgver() { php -r '$j = json_decode(file_get_contents($argv[1]), true); foreach ($j["packages"] ?? $j as $p) {
    if ($p["name"] === $argv[2]) { echo $p["version"]; } }' "$MPCIDIR/vendor/composer/installed.json" "$1"; }
CSV="moodle-cs $(pkgver moodlehq/moodle-cs), PHPCS $(phpcs --version 2>/dev/null | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -1)"
MCV="local_moodlecheck $(pkgver moodlehq/moodle-local_moodlecheck)"
PHPV="PHP $(php -r 'echo PHP_VERSION;')"

# Syntax, per PHP context: every versioned PHP file of the plugin.
php_syntax() { # BINARY
    local f rc=0 n=0
    cd "$PLUGIN" || return 2
    while IFS= read -r -d '' f; do
        n=$((n + 1))
        "$1" -l "$f" > /dev/null 2>> "$QS_OUT/php-syntax-errors.txt" || { echo "syntax error: $f"; rc=1; }
    done < <(cd "$PLUGIN" && plugin_files '*.php')
    echo "checked: $n PHP files with $("$1" -r 'echo PHP_VERSION;')"
    return "$rc"
}
for v in 8.2 8.3 8.4; do
    if command -v "php$v" >/dev/null; then
        run "php-syntax-$v" "PHP $("php$v" -r 'echo PHP_VERSION;') (php -l)" -- php_syntax "php$v"
    else
        extern "php-syntax-$v" "PHP $v" "php$v nicht installiert: lokal nicht geprüft, CI-Pflicht bleibt"
    fi
done
run phpcs "$MPCIV, $CSV" -- moodle-plugin-ci phpcs --max-warnings 0 "$PLUGIN"
phpdoc_step() { phpdoc_checked "$QS_OUT/phpdoc.raw"; local rc=$?; cat "$QS_OUT/phpdoc.raw"; return "$rc"; }
run phpdoc "$MPCIV, $MCV" -- phpdoc_step
run validate "$MPCIV" -- moodle-plugin-ci validate --moodle "$MOODLE" "$PLUGIN"
run savepoints "$MPCIV" -- moodle-plugin-ci savepoints "$PLUGIN"
run xmldb "xmllint $(xmllint --version 2>&1 | head -1 | grep -oE '[0-9]+'), Moodle lib/xmldb/xmldb.xsd" -- \
    xmllint --noout --schema "$MOODLE/lib/xmldb/xmldb.xsd" "$PLUGIN/db/install.xml"
run mustache "$MPCIV, java $(java -version 2>&1 | grep -oE 'version "[^"]+"' | head -1)" -- \
    env -u JAVA_TOOL_OPTIONS moodle-plugin-ci mustache --moodle "$MOODLE" "$PLUGIN"
run grunt "$MPCIV, node $(node -v)" -- bash -c "cd '$MOODLE' && moodle-plugin-ci grunt --max-lint-warnings 0 '$PLUGIN'"
if [ -d "$PLUGIN/yui" ]; then
    # A YUI module would need shifter; this runner does not build YUI, so it cannot pass it.
    selected grunt-yui && row grunt-yui "shifter" "" "FAIL" "-" "0" "yui/ vorhanden, YUI-Build hier nicht unterstützt" \
        "-" "run"
else
    na grunt-yui "shifter" "kein yui/-Verzeichnis im Plugin: kein YUI-Modul zu bauen"
fi
node_syntax() { # every worker, test, Playwright and AMD source file; an ES module (import/export) checked as a module
    local f n=0
    cd "$PLUGIN" || return 2
    for f in worker/*.js worker/testlib/*.js worker/test/*.js tests/playwright/*.js amd/src/*.js; do
        [ -e "$f" ] || continue
        if grep -qE '^\s*(import|export)\s' "$f"; then
            node --input-type=module --check < "$f" || { echo "syntax error: $f"; return 1; }
        else
            node --check "$f" || { echo "syntax error: $f"; return 1; }
        fi
        n=$((n + 1))
    done
    echo "checked: $n files (worker/*.js, worker/testlib, worker/test, tests/playwright, amd/src)"
    [ "$n" -gt 0 ]
}
run node-syntax "node $(node -v)" -- node_syntax
worker_runtime() { # #196 AK05, every iteration: Node semantic, Puppeteer exact and the lockfile consistent, known advisories
    local dir="$QS_OUT/worker-runtime"
    rm -rf "$dir" && mkdir -p "$dir" && cp "$PLUGIN/worker/package.json" "$PLUGIN/worker/package-lock.json" "$dir/" || return 2
    node -e 'const [a,b,c]=process.versions.node.split(".").map(Number); process.exit(a>22||(a===22&&(b>12||(b===12&&c>=0)))?0:1)' \
        || { echo "node $(node -v) is older than 22.12.0"; return 1; }
    local php_min
    php_min=$(sed -n "s/.*NODE_MIN = '\([0-9.]*\)'.*/\1/p" "$PLUGIN/classes/local/runtime_generation.php")
    local php_pin
    php_pin=$(sed -n "s/.*PUPPETEER = '\([0-9.]*\)'.*/\1/p" "$PLUGIN/classes/local/runtime_generation.php")
    (cd "$dir" && node -e '
        const m = require("./package.json"), l = require("./package-lock.json");
        const [min, pin] = process.argv.slice(1);
        const bad = [];
        if (m.dependencies.puppeteer !== pin) bad.push(`package.json puppeteer ${m.dependencies.puppeteer} != ${pin}`);
        if (m.engines.node !== ">=" + min) bad.push(`engines.node ${m.engines.node} != >=${min}`);
        if (l.packages["node_modules/puppeteer"].version !== pin) bad.push("lockfile puppeteer differs");
        for (const [k, v] of Object.entries(l.packages)) { if (k && !(v.resolved && v.integrity)) bad.push(`${k} unresolved`); }
        if (bad.length) { console.log(bad.join("\n")); process.exit(1); }
        console.log(`pinned puppeteer ${pin}, node >= ${min}, ${Object.keys(l.packages).length - 1} locked packages`);
    ' "$php_min" "$php_pin") || return 1
    # The lockfile installs as it is (npm ci refuses a lockfile out of step with the manifest).
    (cd "$dir" && PUPPETEER_SKIP_DOWNLOAD=1 npm ci --ignore-scripts --no-audit --no-fund > /dev/null) || { echo "npm ci failed"; return 1; }
    # Known advisories of the production dependencies; an unreachable registry is said, not taken as clean.
    (cd "$dir" && npm audit --omit=dev --audit-level=high) || { echo "npm audit: high advisories or registry unreachable"; return 1; }
}
run worker-runtime "node $(node -v), npm $(npm -v)" -- worker_runtime
worker_unit() { # the worker's tests read ../amd/src: a copy of the whole plugin, its dependencies installed there
    local copy="$QS_OUT/worker-tree/catquizlab"
    mkdir -p "$copy" && rsync -a --delete --exclude .git --exclude node_modules "$PLUGIN/" "$copy/" || return 2
    cd "$copy/worker" && PUPPETEER_SKIP_DOWNLOAD=1 npm ci --no-audit --no-fund > /dev/null || return 2
    local rc
    # The long sittings by themselves, unmeasured. The other tests also measure the JavaScript as worker-e2e.yml does: the worker's scripts and the page scripts, 90 % each.
    rm -rf coverage && mkdir -p coverage/pages
    (
        [ -n "$CHROME" ] && export PUPPETEER_EXECUTABLE_PATH="$CHROME"
        mapfile -t others < <(find test -name '*.test.js' ! -name long_run.test.js | sort)
        node --test --test-reporter=tap test/long_run.test.js > "$QS_OUT/worker-long.tap" || exit 1
        CATQUIZLAB_PAGE_COV="$PWD/coverage/pages" CATQUIZLAB_AMD_LCOV="$PWD/coverage/amd.info" \
            NODE_OPTIONS="--require $PWD/testlib/page_coverage.js" node --test --experimental-test-coverage \
            --test-coverage-exclude='test/**' --test-coverage-exclude='testlib/**' \
            --test-reporter=tap --test-reporter-destination=stdout \
            --test-reporter=lcov --test-reporter-destination=coverage/lcov.info "${others[@]}"
    ) | tee "$QS_OUT/worker-unit.tap"
    rc=${PIPESTATUS[0]}
    node testlib/page_coverage.js coverage/pages > coverage/pages.info || rc=1
    rm -rf coverage/pages
    python3 "$HERE/tools/coverage/js.py" --root "$copy" --layer worker=coverage/lcov.info --layer worker=coverage/pages.info \
        --layer amd=coverage/amd.info --least 90 --markdown "$QS_OUT/coverage-js.md" --json "$QS_OUT/coverage-js.json" || rc=1
    # node --test exits 0 with skipped, todo or cancelled tests: the summary decides, and there must be tests at all.
    python3 -I - "$QS_OUT/worker-long.tap" "$QS_OUT/worker-unit.tap" <<'EOF' || rc=1
import re, sys
ok = True
for path in sys.argv[1:]:
    text = open(path, encoding='utf-8', errors='replace').read()
    n = {k: int(v) for k, v in re.findall(r'^# (tests|pass|fail|cancelled|skipped|todo) (\d+)$', text, re.M)}
    print('qs: worker summary', n)
    ok = ok and all(k in n for k in ('tests', 'pass', 'fail', 'cancelled', 'skipped', 'todo')) and n['tests'] > 0 \
        and n['pass'] == n['tests'] and n['fail'] == n['cancelled'] == n['skipped'] == n['todo'] == 0
sys.exit(0 if ok else 1)
EOF
    return "$rc"
}
run worker-unit "node $(node -v), puppeteer (worker/package-lock.json)${CHROME:+, $(basename "$(dirname "$(dirname "$CHROME")")")}" \
    -- worker_unit
if command -v "$ACTIONLINT" >/dev/null; then
    run actionlint "actionlint $("$ACTIONLINT" -version | head -1), shellcheck $(shellcheck --version | sed -n 2p | awk '{print $2}')" -- \
        bash -c "cd '$PLUGIN' && '$ACTIONLINT' -shellcheck='$(command -v shellcheck)' .github/workflows/*.yml"
else
    selected actionlint && row actionlint "actionlint" "" "FAIL" "-" "0" "actionlint nicht gefunden (ACTIONLINT)" "-" "run"
fi
run shell "bash -n, shellcheck $(shellcheck --version | sed -n 2p | awk '{print $2}') -S warning" -- bash -c "
    set -e; cd '$PLUGIN'
    for f in cli/*.sh .github/scripts/*.sh .github/static-analysis/*.sh tools/*.sh; do bash -n \"\$f\"; done
    shellcheck -S warning cli/*.sh .github/scripts/*.sh .github/static-analysis/*.sh tools/*.sh"
# The freeze is what its manifest says, and the copy that is tested here is the freeze (#210).
run handover "$(python3 --version)" -- bash -c "
    cd '$HERE' && python3 .github/scripts/handover.py check --sha=\"\$(git rev-parse HEAD)\" --history \\
        && python3 .github/scripts/handover.py check --dir='$PLUGIN'"
run python-selftests "$(python3 --version)" -- bash -c "
    cd '$PLUGIN' && CGS_GIT_DIR='$HERE/.git' bash .github/scripts/ci-gate-selftest.sh all '$QS_OUT/ci-gate-selftest'
    rc=\$?; rm -rf .github/scripts/__pycache__; exit \$rc"
run gate-selftests "bash $BASH_VERSION" -- bash -c "
    cd '$PLUGIN/.github/scripts' && bash test_static_analysis_gate.sh && bash test_preflight.sh"
run qs-selftest "bash $BASH_VERSION" -- env QS_OUT="$QS_OUT/selftest" bash "$PLUGIN/tools/qs.sh" --selftest

# The agreed static analysis, in both API contexts of the CI (Moodle 4.5 and 5.3).
sa() { # MOODLE_ROOT PLUGIN_DIR OUT
    env SA_TOOLS="$SA_TOOLS" PHPSTAN_MOODLE_DIR="$SA_TOOLS/phpstan-moodle" SEMGREP="$SA_TOOLS/venv/bin/semgrep" \
        SEMGREP_RULES="$SA_TOOLS/semgrep-rules" MOODLE_ROOT="$1" PLUGIN_DIR="$2" SA_OUT="$3" \
        bash "$2/.github/static-analysis/run.sh" all
}
if [ -n "$SA_TOOLS" ] && [ -d "$SA_TOOLS" ]; then
    SAV="PHPStan $(php "$SA_TOOLS/phpstan.phar" --version --no-ansi 2>/dev/null | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -1) (level 8), Psalm $(php "$SA_TOOLS/psalm.phar" --version 2>/dev/null | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -1) (level 2) + taint, Semgrep $("$SA_TOOLS/venv/bin/semgrep" --version --disable-version-check 2>/dev/null | head -1)"
    run static-analysis-4.5 "$SAV, Moodle $(git -C "$MOODLE" rev-parse --short HEAD 2>/dev/null)" -- \
        sa "$MOODLE" "$PLUGIN" "$QS_OUT/sa405"
    if [ -n "$MOODLE53" ] && [ -d "$MOODLE53/public/local/catquizlab" ]; then
        run static-analysis-5.3 "$SAV, Moodle $(git -C "$MOODLE53" rev-parse --short HEAD 2>/dev/null)" -- \
            sa "$MOODLE53" "$MOODLE53/public/local/catquizlab" "$QS_OUT/sa503"
    else
        extern static-analysis-5.3 "static analysis" "MOODLE53 nicht gesetzt: lokal nicht geprüft, CI-Pflicht bleibt"
    fi
else
    for c in static-analysis-4.5 static-analysis-5.3; do
        selected "$c" && row "$c" "static analysis" "" "FAIL" "-" "0" "SA_TOOLS fehlt" "-" "run"
    done
fi

# PHPUnit: the whole suite per database, skips fail, R required, the JUnit report must exist and be clean. The server
# version is the one Moodle's PHPUnit header reports for its connection, not a client's.
phpunit_db() { # NAME ENVASSIGNMENTS COVER [MOODLE PLUGIN PUBLIC]
    local name="$1" envs="$2" cover="$3" root="${4:-$MOODLE}" plugin="${5:-$PLUGIN}" public="${6:-}" config rc
    local -a envv=() ini=() cov=()
    read -r -a envv <<< "$envs"
    if [ "$cover" = 1 ]; then
        ini=(-d pcov.enabled=1 -d "pcov.directory=$plugin")
        cov=(--coverage-clover "$QS_OUT/coverage.xml")
        # What a test executes counts for all of it, not for the one class it names (untarget.sh): in the copy only.
        bash "$HERE/tools/coverage/untarget.sh" "$plugin" || return 2
    fi
    cd "$root" || return 2
    env "${envv[@]}" php "${public}admin/tool/phpunit/cli/util.php" --buildconfig > /dev/null || return 2
    # The plugin's own configuration, as moodle-plugin-ci phpunit is given it in the CI: its test suite and its coverage
    # section (tests/coverage.php), not Moodle's top-level configuration with every component in it. phpunit.xml is
    # PHPUnit 9's; from PHPUnit 10 on phpunit-11.xml (with the other one no coverage is written and a warning fails the run).
    config=phpunit.xml
    [ "$(php vendor/bin/phpunit --version | grep -oE '[0-9]+' | head -1)" -ge 10 ] && config=phpunit-11.xml
    env "${envv[@]}" CATQUIZLAB_REQUIRE_R=1 php "${ini[@]}" vendor/bin/phpunit --configuration "$plugin/$config" \
        --fail-on-skipped --fail-on-warning --fail-on-incomplete --log-junit "$QS_OUT/phpunit-$name.junit.xml" \
        "${cov[@]}"
    rc=$?
    junit_clean "$QS_OUT/phpunit-$name.junit.xml" || rc=1
    return "$rc"
}
first=1
for entry in "${PHPUNIT_DBS[@]}"; do
    [ -n "$entry" ] || continue
    name="${entry%%=*}"
    envs="${entry#*=}"
    cover=0
    [ "$first" = 1 ] && [ "$QS_COVERAGE" = 1 ] && [ -z "$MOODLE53" ] && cover=1
    if selected "phpunit-$name"; then
        tool="PHPUnit $(cd "$MOODLE" && php vendor/bin/phpunit --version | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -1), $PHPV"
        [ "$cover" = 1 ] && tool="$tool, pcov $(php -r 'echo phpversion("pcov");')"
        run "phpunit-$name" "$tool" -- phpunit_db "$name" "$envs" "$cover"
        # The server the suite talked to, as Moodle's PHPUnit header reports its connection (not a client's version).
        server=$(grep -m1 -oE '(pgsql|mariadb|mysqli|sqlsrv): [^,)]+' "$QS_OUT/phpunit-$name.log" || echo "unbekannt")
        awk -F'\t' -v OFS='\t' -v n="phpunit-$name" -v s="$server" '$1 == n { $2 = $2 ", server " s } 1' "$MATRIX" \
            > "$MATRIX.tmp" && mv "$MATRIX.tmp" "$MATRIX"
    fi
    first=0
done
if selected phpunit-moodle53; then
    if [ -z "$MOODLE53" ]; then
        extern phpunit-moodle53 "PHPUnit" "MOODLE53 nicht gesetzt: lokal nicht geprüft, CI-Pflicht bleibt"
    else
        tool="PHPUnit $(cd "$MOODLE53" && php vendor/bin/phpunit --version | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -1), $PHPV"
        cover=0
        if [ "$QS_COVERAGE" = 1 ]; then
            cover=1
            tool="$tool, pcov $(php -r 'echo phpversion("pcov");')"
        fi
        run phpunit-moodle53 "$tool" -- phpunit_db moodle53 "" "$cover" "$MOODLE53" "$MOODLE53/public/local/catquizlab" public/
        server=$(grep -m1 -oE '(pgsql|mariadb|mysqli|sqlsrv): [^,)]+' "$QS_OUT/phpunit-moodle53.log" || echo "unbekannt")
        awk -F'\t' -v OFS='\t' -v s="$server" '$1 == "phpunit-moodle53" { $2 = $2 ", server " s } 1' "$MATRIX" \
            > "$MATRIX.tmp" && mv "$MATRIX.tmp" "$MATRIX"
    fi
fi
coverage_all() { # the site's checks, then one report of both and its thresholds
    local root="${MOODLE53:-$MOODLE}" plugin="$PLUGIN" assignment
    [ -n "$MOODLE53" ] && plugin="$MOODLE53/public/local/catquizlab"
    [ -n "$QS_COVERAGE_DB" ] || { echo "QS_COVERAGE_DB fehlt"; return 2; }
    (
        for assignment in $QS_COVERAGE_DB; do export "${assignment?}"; done
        [ -n "$CHROME" ] && export PUPPETEER_EXECUTABLE_PATH="$CHROME"
        MOODLE="$root" WORK="$QS_OUT/coverage-site" HITS="$QS_OUT/coverage-hits" bash "$HERE/tools/coverage/run.sh"
    ) || return 1
    bash "$HERE/tools/coverage/report.sh" --clover "$QS_OUT/coverage.xml" --plugin "$plugin" --vendor "$root/vendor" \
        --hits "$QS_OUT/coverage-hits" --sha "$(git -C "$HERE" rev-parse HEAD 2>/dev/null || echo unknown)" \
        --out "$QS_OUT/coverage-php" --least 90
}
if selected coverage; then
    if [ "$QS_COVERAGE" = 1 ] && [ -f "$QS_OUT/coverage.xml" ]; then
        run coverage "run.sh, coverage_check.py, pcov $(php -r 'echo phpversion("pcov");')" -- coverage_all
    elif [ "$QS_COVERAGE" = 1 ]; then
        row coverage "coverage_check.py" "" "FAIL" "-" "0" "kein Clover-Report (PHPUnit-Lauf fehlt oder schrieb keinen)" "-" "run"
    fi
fi

# The tool environment a result depends on: tool versions, the Moodle trees, the analysis pins, the engine commits and
# pins. A result taken in another environment is not reused.
envhash() {
    {
        echo "$PHPV $MPCIV $CSV $MCV node $(node -v) $(python3 --version)"
        for v in 8.2 8.4; do command -v "php$v" >/dev/null && "php$v" -r 'echo PHP_VERSION, "\n";'; done
        git -C "$MOODLE" rev-parse HEAD 2>/dev/null
        [ -n "$MOODLE53" ] && git -C "$MOODLE53" rev-parse HEAD 2>/dev/null
        [ -n "$SA_TOOLS" ] && [ -f "$SA_TOOLS/pins.json" ] && cat "$SA_TOOLS/pins.json"
        for f in "$MOODLE"/../engine*-manifest.txt; do [ -f "$f" ] && grep -v '^#' "$f"; done
        sha256sum < "$PLUGIN/.github/engine-pins.env"
    } | sha256sum | cut -d' ' -f1
}
envhash > "$QS_OUT/envhash.txt"

# Results of an earlier run for what did not run now: only PASS or N/A with a reason, the same scope hash and the same
# tool environment (envhash.txt).
if [ -n "$REUSE" ]; then
    tail -n +2 "$REUSE/matrix.tsv" | cut -f1 > "$MATRIX.reuse-candidates"
    sameenv=0
    [ -f "$REUSE/envhash.txt" ] && cmp -s "$REUSE/envhash.txt" "$QS_OUT/envhash.txt" && sameenv=1
    [ "$sameenv" = 1 ] || echo "reuse: Werkzeug-/Engine-Umgebung von $REUSE weicht ab oder fehlt: nichts wiederverwendet"
    while [ "$sameenv" = 1 ] && IFS= read -r name; do
        [ -n "$name" ] || continue
        grep -q "^$name	" "$MATRIX" && continue
        old=$(grep -m1 "^$name	" "$REUSE/matrix.tsv")
        status=$(cut -f5 <<< "$old"); reason=$(cut -f8 <<< "$old"); oldhash=$(cut -f4 <<< "$old")
        if { [ "$status" = PASS ] || { [ "$status" = "N/A" ] && [ -n "$reason" ]; }; } && \
            [ "$oldhash" = "$(scope_hash "$name")" ]; then
            printf '%s\treuse:%s\n' "$(cut -f1-9 <<< "$old")" "$REUSE" >> "$MATRIX"
            echo "$name: $status (wiederverwendet aus $REUSE, Scope-Hash gleich)"
        else
            echo "$name: nicht wiederverwendbar (Status $status oder Scope geändert)"
        fi
    done < "$MATRIX.reuse-candidates"
    rm -f "$MATRIX.reuse-candidates"
fi

F2=$(freeze "$QS_OUT/freeze-after.txt")
echo "freeze after: $F2"
# The copy tested must be the checkout's versioned files, byte for byte; else its results belong to no commit.
if [ -n "$TREE" ] && [ "$PLUGIN" != "$HERE" ]; then
    FC=$(cd "$HERE" && git ls-files -z | sed -z 's|^|./|' | LC_ALL=C sort -z | xargs -0 sha256sum | sha256sum | cut -d' ' -f1)
    echo "checkout freeze (git ls-files): $FC"
    if [ "$FC" != "$F2" ]; then
        echo "geprüfte Kopie ($F2) ist nicht der Checkout ($FC)"
        F2="$F2 (Kopie != Checkout $FC)"
    fi
fi
{
    echo "plugin tested: $PLUGIN"
    [ -n "$TREE" ] && echo "checkout: $HERE, $TREE"
    echo "$PHPV; $MPCIV; $CSV; $MCV; node $(node -v); $(python3 --version)"
    for f in "$MOODLE/../engine"*-manifest.txt; do [ -f "$f" ] && { echo "--- $(basename "$f")"; cat "$f"; }; done
    echo "engine-pins.env sha256 $(sha256sum "$PLUGIN/.github/engine-pins.env" | cut -d' ' -f1)"
} > "$QS_OUT/versions.txt"
decide "$MATRIX" "$F1" "$F2" | tee "$QS_OUT/status.txt"
exit "${PIPESTATUS[0]}"
