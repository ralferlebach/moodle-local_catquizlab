#!/usr/bin/env bash
# What pages, commands, tasks, installation, upgrade and uninstallation execute, checked and recorded (#205).
#
#     MOODLE=/path/to/moodle WORK=/new/dir HITS=/dir/for/records DB=pgsql|mariadb DBPORT=… DBUSER=… DBPASS=… \
#         bash tools/coverage/run.sh [install http runs cli uninstall upgrade]
#
# A site of its own (tools/site.sh) with this checkout as the plugin and the engine plugins of MOODLE. Each part asserts
# what it does (tools/coverage/http_checks.py, cli_checks.py, upgrade_checks.php); a part that fails fails the run, and
# nothing is recorded as good that was not checked. Every PHP process writes what it executed to HITS (prepend.php), to
# be merged with PHPUnit's report by merge.py. Without pcov the checks run all the same and nothing is recorded.
# KEEP=1 leaves the site for a look. WORKER_MODULES names node_modules of the worker that are there already; without
# it they are installed with npm ci. The browser is the one of PUPPETEER_EXECUTABLE_PATH or puppeteer's own.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
: "${MOODLE:?}" "${WORK:?}" "${HITS:?}" "${DB:?}" "${DBHOST:=127.0.0.1}" "${DBPORT:?}" "${DBUSER:?}" "${DBPASS:=}"
PHP=${PHP:-php}
PGBIN=${PGBIN:-}
PORT=${PORT:-8123}
NAME="cqlcov$$"
PARTS=" ${*:-install http runs cli uninstall upgrade} "
[ ! -e "$WORK" ] || { echo "WORK exists already: $WORK" >&2; exit 2; }
mkdir -p "$WORK/ini" "$HITS"
SITE_URL="http://127.0.0.1:$PORT"
# shellcheck disable=SC2016
SITE_CONFIG='$CFG->local_catquizlab_testfaults = 1;'
# shellcheck source=tools/site.sh
. "$HERE/tools/site.sh"

SERVER=""
cleanup() {
    local code=$?
    [ -n "$SERVER" ] && kill "$SERVER" 2>/dev/null
    if [ "${KEEP:-0}" != 1 ]; then drop_sites; fi
    [ "$code" = 0 ] && echo "COVERAGE RUN PASS ($DB)" || echo "COVERAGE RUN FAIL ($DB, exit $code)"
    exit "$code"
}
trap cleanup EXIT

plugin() { # the checkout (or a commit of it) as the plugin of a site
    local target="$WORK/$1/moodle/${PUBLIC}local/catquizlab"
    rm -rf "$target"
    mkdir -p "$target"
    if [ -n "${2:-}" ]; then
        git -C "$HERE" archive "$2" | tar -x -C "$target"
    else
        rsync -a --exclude .git --exclude node_modules --exclude __pycache__ "$HERE/" "$target/"
    fi
}
record() { # from here on every PHP process of this shell writes what it executed
    export CQL_COV_DIR="$HITS" CQL_COV_PLUGIN="$WORK/$1/moodle/${PUBLIC}local/catquizlab"
    cat > "$WORK/ini/zz-coverage.ini" <<EOF
auto_prepend_file=$HERE/tools/coverage/prepend.php
pcov.enabled=1
pcov.directory=$CQL_COV_PLUGIN
max_input_vars=5000
memory_limit=1024M
EOF
    export PHP_INI_SCAN_DIR=":$WORK/ini"
}
stop_recording() { unset CQL_COV_DIR CQL_COV_PLUGIN PHP_INI_SCAN_DIR; }
part() { case "$PARTS" in *" $1 "*) echo "== $1"; return 0 ;; *) return 1 ;; esac; }
quiet() { # output only when it fails
    local log="$WORK/log.txt"
    "$@" > "$log" 2>&1 || { tail -40 "$log"; return 1; }
}
CLI() { "$PHP" "$WORK/a/moodle/${PUBLIC}local/catquizlab/cli/$1" "${@:2}"; }

echo "== site"
site a
plugin a
create_db "${NAME}_a"
if part install; then record a; fi
quiet admin a install_database.php --agree-license --adminpass='Cover-1!' --adminemail=admin@example.com --fullname=Cover \
    --shortname=cover
quiet admin a adhoc_task.php --execute
record a
SITE="$WORK/a/moodle" CONFIG="$WORK/a/moodle/config.php"

if part http || part runs || part cli; then
    echo "== data"
    : > "$WORK/data.env"
    CLI e2e_prepare.php --persons=2 --name='Cover provisioned' > "$WORK/prepare.txt" 2>&1 || { tail -30 "$WORK/prepare.txt"; exit 1; }
    sed -n 's/^runid=/PROVISIONED_RUNID=/p; s/^experimentid=/PROVISIONED_EXPERIMENTID=/p' "$WORK/prepare.txt" >> "$WORK/data.env"
    for state in running calculating blocked finished empty parallel overview batch stopped technical rows; do
        CLI seed_progress.php --state="$state" 2>&1 | grep -E '^[A-Z_]+=' | sed "s/^/$(echo "$state" | tr '[:lower:]' '[:upper:]')__/" >> "$WORK/data.env"
    done
    CLI seed_results.php 2>&1 | grep -E '^[A-Za-z_]+=' | sed 's/^/RESULTS__/' >> "$WORK/data.env" || true
    CLI seed_modes.php 2>&1 | grep -E '^[A-Za-z_]+=' | sed 's/^/MODES__/' >> "$WORK/data.env" || true
    CLI seed_reference.php 2>&1 | grep -E '^[A-Za-z_]+=' | sed 's/^/REFERENCE__/' >> "$WORK/data.env" || true
    CLI seed_remeasure.php 2>&1 | grep -E '^[A-Za-z_]+=' | sed 's/^/REMEASURE__/' >> "$WORK/data.env" || true
    cat "$WORK/data.env"
fi
if part http; then
    "$PHP" "$HERE/tools/coverage/people.php" --config="$CONFIG" > "$WORK/people.json"
    PHP_CLI_SERVER_WORKERS=4 "$PHP" -S "127.0.0.1:$PORT" -t "$SITE/$PUBLIC" > "$WORK/server.txt" 2>&1 &
    SERVER=$!
    sleep 2
    python3 "$HERE/tools/coverage/http_checks.py" --url="$SITE_URL" --config="$CONFIG" --people="$WORK/people.json" \
        --data="$WORK/data.env" --php="$PHP"
    kill "$SERVER"; wait "$SERVER" 2>/dev/null || true
    SERVER=""
fi
if part runs; then
    # Two small runs played by the real worker in a real browser, the second with lost answers and slow pages, and what
    # was recorded of both compared: the way from the plan to the result as it is used, and the server's side of it.
    # Then what an operator takes out of the site, fetched through the web server and checked line by line.
    WORKER="$SITE/${PUBLIC}local/catquizlab/worker"
    if [ -n "${WORKER_MODULES:-}" ]; then ln -s "$WORKER_MODULES" "$WORKER/node_modules"
    else (cd "$WORKER" && quiet npm ci --no-audit --no-fund); fi
    PHP_CLI_SERVER_WORKERS=4 "$PHP" -S "127.0.0.1:$PORT" -t "$SITE/$PUBLIC" > "$WORK/server.txt" 2>&1 &
    SERVER=$!
    sleep 2
    setting() { "$PHP" "$SITE/admin/cli/cfg.php" --component=local_catquizlab --name="$1" --set="$2"; }
    played() { sed -n 's/.*Defined experiment \([0-9]*\)\..*/\1/p' "$1" | head -1; }
    small=('--strategies=classic,fastest' --persons=2 --minanswers=10 --minutes=15 --no-navigation-failures --keep)
    # The engine writes down what each selection took, for the reports the commands make of it.
    "$PHP" "$SITE/admin/cli/cfg.php" --component=local_catquiz --name=attempttrace --set=1
    setting retry_spread 0
    setting loadguard_minfailures 0
    CLI smoke.php "${small[@]}" --concurrency=1 > "$WORK/smoke-a.txt" 2>&1 || { tail -60 "$WORK/smoke-a.txt"; exit 1; }
    CATQUIZLAB_FAULTS=endexecution@5,slowresponse@7 CLI smoke.php "${small[@]}" --concurrency=4 --expect-injected-ends=4 \
        > "$WORK/smoke-b.txt" 2>&1 || { tail -60 "$WORK/smoke-b.txt"; exit 1; }
    for run in a b; do CLI golden_pairs.php --list --experimentid="$(played "$WORK/smoke-$run.txt")" --out="$WORK/$run.csv"; done
    CLI golden_pairs.php --compare "$WORK/a.csv" "$WORK/b.csv"
    CLI accept_exports.php --experimentid="$(played "$WORK/smoke-a.txt")" > "$WORK/exports.txt" 2>&1 || { tail -40 "$WORK/exports.txt"; exit 1; }
    # A run with sittings that nobody played: the check writes requests of the last days for one of them, and a run with
    # requests of its own would have two pasts in one file.
    # shellcheck disable=SC2016
    withsittings=$("$PHP" -r 'define("CLI_SCRIPT", true); require($argv[1]); echo (int) $DB->get_field_sql("SELECT MAX(r.id)
        FROM {local_catquizlab_run} r JOIN {local_catquizlab_attempt} a ON a.runid = r.id WHERE r.experimentid = ?", [$argv[2]]);' \
        "$CONFIG" "$(sed -n 's/^RESULTS__PLOTS_EXPERIMENTID=//p' "$WORK/data.env")")
    CLI accept_logs.php --runid="$withsittings" --lines=20000 --tailseconds=20 > "$WORK/logs.txt" 2>&1 || { tail -40 "$WORK/logs.txt"; exit 1; }
    echo "PLAYED_EXPERIMENTID=$(played "$WORK/smoke-b.txt")" >> "$WORK/data.env"
    # The preparation, by its button: everything it needs is there now.
    [ -s "$WORK/people.json" ] || "$PHP" "$HERE/tools/coverage/people.php" --config="$CONFIG" > "$WORK/people.json"
    python3 "$HERE/tools/coverage/http_checks.py" --url="$SITE_URL" --config="$CONFIG" --people="$WORK/people.json" \
        --data="$WORK/data.env" --php="$PHP" --only=setup,results_pages,whole_life
    kill "$SERVER"; wait "$SERVER" 2>/dev/null || true
    SERVER=""
fi
if part cli; then
    python3 "$HERE/tools/coverage/cli_checks.py" --plugin="$CQL_COV_PLUGIN" --config="$CONFIG" --data="$WORK/data.env" \
        --php="$PHP" --work="$WORK/cli"
fi
if part uninstall; then
    quiet admin a uninstall_plugins.php --plugins=local_catquizlab --run
fi
if part upgrade; then
    # By Moodle's own upgrade, every step on the way: from the first version with the lab's tables (0.1.x, 2026081000), from
    # one with old scales and twins to convert (2026091411), and from a site installed with the build before this one
    # (2026122500). Afterwards the tables are those of a new site.
    for from in "${FIRST_COMMIT:-9a46fb44f431741e4bdf2bed814f1d8f530625c2}" ${MIDDLE_COMMIT-cf01bf3fbf778bcc3f711c7c995647a04a38dabf} ${LAST_COMMIT-4373f1dafd60915fddde864b43e764f0fd6cc027}; do
        stop_recording
        rm -rf "$WORK/b"
        site b
        plugin b "$from"
        sql "DROP DATABASE IF EXISTS ${NAME}_b"
        create_db "${NAME}_b"
        quiet admin b install_database.php --agree-license --adminpass='Cover-1!' --adminemail=admin@example.com --fullname=Cover \
            --shortname=cover
        "$PHP" "$HERE/tools/coverage/upgrade_checks.php" --config="$WORK/b/moodle/config.php" --phase=before --file="$WORK/before.json"
        plugin b
        record b
        quiet admin b upgrade.php --non-interactive
        "$PHP" "$HERE/tools/coverage/upgrade_checks.php" --config="$WORK/b/moodle/config.php" --phase=after --file="$WORK/before.json"
    done
fi
echo "$(find "$HITS" -name '*.json' | wc -l) processes recorded"
