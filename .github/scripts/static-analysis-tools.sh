#!/usr/bin/env bash
# Install the static analysis tools of the gate, pinned, and write what was installed (#190 AK01/AK04).
#
#     bash .github/scripts/static-analysis-tools.sh <tools dir> <manifest.json>
#
# Reads .github/static-analysis-pins.env (versions, URLs, SHA-256, commits) and .github/static-analysis-semgrep.txt
# (Semgrep and its Python packages with hashes). Into <tools dir>: phpstan.phar and psalm.phar (each checked against
# its SHA-256), phpstan-moodle/ and semgrep-rules/ (each checked out at its commit, the commit read back), venv/ with
# Semgrep (pip --require-hashes). Any mismatch, failed download or missing tool ends nonzero — no tool is used
# unchecked. Then prints the environment run.sh needs (SA_TOOLS, PHPSTAN_MOODLE_DIR, SEMGREP, SEMGREP_RULES) as
# KEY=value lines for $GITHUB_ENV, and writes the manifest (tool versions and digests as found, not as intended).
set -euo pipefail
here="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
tools="${1:?usage: static-analysis-tools.sh <tools dir> <manifest.json>}"
manifest="${2:?usage: static-analysis-tools.sh <tools dir> <manifest.json>}"
# shellcheck source=/dev/null
. "$here/static-analysis-pins.env"
mkdir -p "$tools"
tools="$(cd "$tools" && pwd)"

fetch() { # url target sha256
    local url="$1" target="$2" want="$3" try got
    for try in 1 2 3; do
        if curl -fsSL --retry 2 -o "$target.part" "$url"; then
            break
        fi
        rm -f -- "$target.part"
        [ "$try" -lt 3 ] && sleep $((try * 10))
    done
    [ -f "$target.part" ] || { echo "::error::$url not downloaded" >&2; return 1; }
    got="$(sha256sum "$target.part" | cut -d' ' -f1)"
    if [ "$got" != "$want" ]; then
        rm -f -- "$target.part"
        echo "::error::$url: SHA-256 $got, pinned $want" >&2
        return 1
    fi
    mv -- "$target.part" "$target"
}

clone_at() { # repo dir commit [sparse dirs...]
    local repo="$1" dir="$2" commit="$3" got
    shift 3
    rm -rf -- "${dir:?}"
    git init -q "$dir"
    git -C "$dir" remote add origin "$repo"
    if [ "$#" -gt 0 ]; then
        git -C "$dir" sparse-checkout set "$@"
    fi
    git -C "$dir" fetch -q --depth 1 origin "$commit"
    git -C "$dir" checkout -q FETCH_HEAD
    got="$(git -C "$dir" rev-parse HEAD)"
    if [ "$got" != "$commit" ]; then
        echo "::error::$repo: checked out $got, pinned $commit" >&2
        return 1
    fi
}

fetch "$PHPSTAN_URL" "$tools/phpstan.phar" "$PHPSTAN_SHA256"
fetch "$PSALM_URL" "$tools/psalm.phar" "$PSALM_SHA256"
clone_at "$PHPSTAN_MOODLE_REPO" "$tools/phpstan-moodle" "$PHPSTAN_MOODLE_SHA"
# shellcheck disable=SC2086 # the directory list is a list
clone_at "$SEMGREP_RULES_REPO" "$tools/semgrep-rules" "$SEMGREP_RULES_SHA" $SEMGREP_RULES_DIRS
for d in $SEMGREP_RULES_DIRS; do
    [ -d "$tools/semgrep-rules/$d" ] || { echo "::error::semgrep-rules: $d missing at $SEMGREP_RULES_SHA" >&2; exit 1; }
done

python3 -m venv "$tools/venv"
"$tools/venv/bin/pip" install --quiet --disable-pip-version-check --require-hashes --no-deps \
    -r "$here/static-analysis-semgrep.txt"

phpstan_v="$(php "$tools/phpstan.phar" --version --no-ansi 2>&1 | head -1)"
psalm_v="$(php "$tools/psalm.phar" --version 2>&1 | head -1)"
semgrep_v="$("$tools/venv/bin/semgrep" --version --disable-version-check 2>/dev/null | head -1)"
case "$phpstan_v" in *"$PHPSTAN_VERSION"*) ;; *) echo "::error::phpstan says '$phpstan_v'" >&2; exit 1 ;; esac
case "$psalm_v" in *"$PSALM_VERSION"*) ;; *) echo "::error::psalm says '$psalm_v'" >&2; exit 1 ;; esac
[ "$semgrep_v" = "$SEMGREP_VERSION" ] || { echo "::error::semgrep says '$semgrep_v'" >&2; exit 1; }

PHPSTAN_V="$phpstan_v" PSALM_V="$psalm_v" SEMGREP_V="$semgrep_v" TOOLS="$tools" \
python3 - "$manifest" "$here/static-analysis-semgrep.txt" <<'PY'
import hashlib, json, os, subprocess, sys

def sha(path):
    with open(path, 'rb') as f:
        return hashlib.sha256(f.read()).hexdigest()

def head(path):
    return subprocess.run(['git', '-C', path, 'rev-parse', 'HEAD'], check=True, capture_output=True,
                          text=True).stdout.strip()

tools = os.environ['TOOLS']
out = {
    'phpstan': {'version': os.environ['PHPSTAN_V'], 'sha256': sha(f'{tools}/phpstan.phar'), 'level': 8},
    'psalm': {'version': os.environ['PSALM_V'], 'sha256': sha(f'{tools}/psalm.phar'), 'errorLevel': 2,
              'taint': True},
    'phpstan-moodle': {'commit': head(f'{tools}/phpstan-moodle')},
    'semgrep': {'version': os.environ['SEMGREP_V'], 'requirements_sha256': sha(sys.argv[2])},
    'semgrep-rules': {'commit': head(f'{tools}/semgrep-rules')},
    'php': subprocess.run(['php', '-r', 'echo PHP_VERSION;'], check=True, capture_output=True, text=True).stdout,
    'scope': {
        'phpstan/psalm': 'the plugin without tests/, worker/, amd/, node_modules/, .github/ (static-analysis/phpstan.neon, psalm.xml)',
        'taint': 'the same files; Moodle sources and sinks: static-analysis/moodle-taint.phpstub, MoodleParamTaintPlugin.php',
        'semgrep': 'the plugin with registry rules php, javascript, generic/secrets and static-analysis/semgrep-moodle.yml',
    },
}
for key in ('GITHUB_SHA', 'GITHUB_RUN_ID', 'GITHUB_RUN_ATTEMPT', 'MOODLE_BRANCH'):
    if os.environ.get(key):
        out[key.lower()] = os.environ[key]
with open(sys.argv[1], 'w') as f:
    json.dump(out, f, indent=2, sort_keys=True)
PY

echo "SA_TOOLS=$tools"
echo "PHPSTAN_MOODLE_DIR=$tools/phpstan-moodle"
echo "SEMGREP=$tools/venv/bin/semgrep"
echo "SEMGREP_RULES=$tools/semgrep-rules"
