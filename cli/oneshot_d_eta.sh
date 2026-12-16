#!/usr/bin/env bash
# #181 D (2026120900): the real load comparison of the forecast, as approved, on an isolated development site. One call, run
# as the web server user from a directory it may enter:
#
#     MOODLE_ROOT=/srv/cql-dev/moodle OUT=/srv/cql-dev/d-run \
#     RESEARCH_DBHOST=... RESEARCH_DBPORT=... RESEARCH_DBNAME=... RESEARCH_PREFIX=... RESEARCH_DATAROOT=... \
#     RESEARCH_WWWROOT=... bash local/catquizlab/cli/oneshot_d_eta.sh [--preflight-only | --restore]
#
# The parameters are the approved ones and cannot be changed here: cli/eta_load_compare.sh with PLANNED=100 (only
# planned), CAPS='0:6 600:3 1200:6' (at most 6 real slots), GUARD=3, PERSONS=40, POOL=300, MINUTES=240.
# eta_load_compare.sh turns the load guard's minimum down, changes three more settings and injects execution ends: the
# site must be an isolated test site. Preflight (exit 3, nothing changed):
# - every variable set; OUT new or empty;
# - from config.php (cli/isolation_check.php): the site's database, prefix, dataroot and URL are none of the research
#   instance's, the dataroots do not overlap, and the site declares itself a test site ($CFG->local_catquizlab_testfaults);
# - from the site (cli/isolation_site.php): local_catquizlab, local_catquiz and mod_adaptivequiz installed, the worker's Node path set
#   and executable, no experiment in progress;
# - room: 10 GB free in OUT and in the site's dataroot, 4 GB of memory available, load below the CPU count.
# Interrupted (a kill, a reboot): eta_load_compare.sh keeps the settings as they were in OUT/settings-before.env and
# refuses a second start; --restore puts them back, stops its slot changer and smoke.php and stops and deletes the
# experiment (eta_load_compare.sh RESTORE_ONLY=1). resources.log samples load, memory and processes every 30 s.
# At the end: the deliverables checked (report.txt/json, eta-probe.jsonl, watch-page.jsonl, smoke.log, caps.log),
# whether the experiment ended in time (report.json: experimentend, six run ends), summary.txt and SHA256SUMS.
# Exit: eta_load_compare.sh's status (0 only when smoke.php and the report both passed), 5 when a deliverable is missing
# or the experiment did not end, 3 when the preflight refused.
set -u
MODE="${1:-run}"
fail() { echo "oneshot_d_eta: $*" >&2; exit 3; }
for v in MOODLE_ROOT OUT RESEARCH_DBHOST RESEARCH_DBPORT RESEARCH_DBNAME RESEARCH_PREFIX RESEARCH_DATAROOT \
        RESEARCH_WWWROOT; do
    [ -n "${!v:-}" ] || fail "$v is not set"
done
[ -f "$MOODLE_ROOT/config.php" ] || fail "no config.php in $MOODLE_ROOT"
PLUGIN="$MOODLE_ROOT/local/catquizlab"
[ -d "$PLUGIN" ] || PLUGIN="$MOODLE_ROOT/public/local/catquizlab"
[ -f "$PLUGIN/cli/eta_load_compare.sh" ] || fail "local_catquizlab not found under $MOODLE_ROOT"

if [ "$MODE" = "--restore" ]; then
    RESTORE_ONLY=1 MOODLE_ROOT="$MOODLE_ROOT" OUT="$OUT" bash "$PLUGIN/cli/eta_load_compare.sh"
    exit $?
fi
if [ -e "$OUT" ] && [ -n "$(ls -A "$OUT" 2>/dev/null)" ]; then
    fail "$OUT is not empty: one call, one directory (after an interruption: --restore first, then a new OUT)"
fi
mkdir -p "$OUT" || fail "cannot create $OUT"
LOG="$OUT/preflight.txt"
: > "$LOG"
note() { echo "$*" | tee -a "$LOG"; }
inside() {
    local a b
    a="$(realpath -m "$1")"; b="$(realpath -m "$2")"
    [ "$a" = "$b" ] || [ "${a#"$b"/}" != "$a" ]
}
free_gb() { df -Pk "$1" 2>/dev/null | awk 'NR==2 {print int($4/1048576)}'; }

note "# #181 D preflight, $(date -Is), host $(hostname)"
json="$(cd "$MOODLE_ROOT" && php "$PLUGIN/cli/isolation_check.php")" || fail "config.php could not be read"
echo "$json" > "$OUT/config.json"
got="$(php -r '$j = json_decode($argv[1], true); $s = $j["site"];
    echo implode("\t", [$s["dbhost"], $s["dbport"], $s["dbname"], $s["prefix"], $s["dataroot"], rtrim($s["wwwroot"], "/"),
        $j["testfaults"] ? 1 : 0]);' "$json")"
IFS=$'\t' read -r host port db prefix data www faults <<< "$got"
if [ "$host:$port/$db" = "$RESEARCH_DBHOST:$RESEARCH_DBPORT/$RESEARCH_DBNAME" ] && [ "$prefix" = "$RESEARCH_PREFIX" ]; then
    fail "the site's database and prefix are the research instance's"
fi
if [ "$host:$port/$db" = "$RESEARCH_DBHOST:$RESEARCH_DBPORT/$RESEARCH_DBNAME" ]; then
    note "note: same database as the research instance, prefix $prefix of its own - refused all the same"
    fail "the site shares the research instance's database (an own database is required)"
fi
inside "$data" "$RESEARCH_DATAROOT" && fail "the site's dataroot lies in the research dataroot"
inside "$RESEARCH_DATAROOT" "$data" && fail "the research dataroot lies in the site's dataroot"
[ "$www" != "${RESEARCH_WWWROOT%/}" ] || fail "the site's URL is the research instance's"
[ "$faults" = 1 ] || fail "the site does not declare itself a test site (\$CFG->local_catquizlab_testfaults)"
note "site: $host:$port/$db prefix $prefix, dataroot $data, $www, test site - isolated from the research instance"

sitejson="$(cd "$MOODLE_ROOT" && php "$PLUGIN/cli/isolation_site.php")" || fail "the site could not be read"
echo "$sitejson" > "$OUT/site.json"
got="$(php -r '$j = json_decode($argv[1], true); $v = $j["versions"];
    echo implode("\t", [$v["local_catquizlab"], $v["local_catquiz"], $v["mod_adaptivequiz"], $j["workernode"],
        $j["experimentsrunning"]]);' "$sitejson")"
IFS=$'\t' read -r vlab vcat vaq node running <<< "$got"
[ -n "$vlab" ] && [ -n "$vcat" ] && [ -n "$vaq" ] || fail "plugin or engine not installed (lab '$vlab', catquiz '$vcat', adaptivequiz '$vaq')"
[ -n "$node" ] && [ -x "$node" ] || fail "the worker's Node path '$node' is not set or not executable"
[ "$running" = 0 ] || fail "$running experiment(s) in progress on the site"
[ "$(free_gb "$OUT")" -ge 10 ] || fail "less than 10 GB free in $OUT"
[ "$(free_gb "$data")" -ge 10 ] || fail "less than 10 GB free in $data"
mem=$(awk '/MemAvailable/ {print int($2/1048576)}' /proc/meminfo)
[ "$mem" -ge 4 ] || fail "only $mem GB of memory available (4 GB needed)"
load=$(cut -d' ' -f1 /proc/loadavg); cpus=$(nproc)
awk -v l="$load" -v c="$cpus" 'BEGIN {exit !(l < c)}' || fail "load $load is not below the CPU count $cpus"
{
    echo "date: $(date -Is)"
    php -v | head -1
    "$node" --version | sed 's/^/node: /'
    echo "versions: lab $vlab, catquiz $vcat, adaptivequiz $vaq"
    # The code that ran, by its content (re-audit 16.12.2026, #181 DoD06): a plugin copy is not a checkout, and a stale
    # .git left in it named commit 5cabd8f for code that was 7fa7f96. The same hash as "git write-tree" of the export
    # (tools: repo_export.py) is not claimed; this is the hash of the files as they were run.
    printf 'local_catquizlab files (excluding .git, node_modules): sha256 %s over %s files\n' \
        "$(cd "$PLUGIN" && find . \( -name .git -o -name node_modules \) -prune -o -type f -print0 | LC_ALL=C sort -z \
            | xargs -0 sha256sum | sha256sum | cut -c1-64)" \
        "$(cd "$PLUGIN" && find . \( -name .git -o -name node_modules \) -prune -o -type f -print | wc -l)"
    if [ -d "$PLUGIN/.git" ]; then
        echo "note: $PLUGIN/.git exists (HEAD $(git -C "$PLUGIN" rev-parse --short HEAD 2>/dev/null)) — not the code that ran"
    fi
    sha256sum "$PLUGIN/version.php" "$PLUGIN/cli/eta_load_compare.sh" "$PLUGIN/cli/smoke.php" "$0"
} > "$OUT/versions.txt" 2>&1
note "host: $cpus CPUs, $mem GB available, load $load; versions: $OUT/versions.txt"
note "preflight: PASS"
[ "$MODE" = "--preflight-only" ] && exit 0

(
    while :; do
        printf '%s load=%s memavail_mb=%s php=%s node=%s chrome=%s\n' "$(date +%s)" \
            "$(cut -d' ' -f1-3 /proc/loadavg)" "$(awk '/MemAvailable/ {print int($2/1024)}' /proc/meminfo)" \
            "$(pgrep -c php)" "$(pgrep -c node)" "$(pgrep -c -f 'chrom(e|ium)')"
        sleep 30
    done
) >> "$OUT/resources.log" 2>&1 &
SAMPLER=$!
trap 'kill "$SAMPLER" 2>/dev/null' EXIT

start=$(date +%s)
MOODLE_ROOT="$MOODLE_ROOT" OUT="$OUT" PLANNED=100 CAPS='0:6 600:3 1200:6' GUARD=3 PERSONS=40 POOL=300 MINUTES=240 \
    bash "$PLUGIN/cli/eta_load_compare.sh" > "$OUT/eta_load_compare.out" 2>&1
rc=$?
end=$(date +%s)
missing=""
for f in report.txt report.json eta-probe.jsonl watch-page.jsonl smoke.log caps.log; do
    [ -s "$OUT/$f" ] || missing="$missing $f"
done
ended="$(php -r '$r = json_decode((string) @file_get_contents($argv[1]), true);
    echo (is_array($r) && !empty($r["experimentend"]) && count((array) ($r["runends"] ?? [])) === 6) ? "yes" : "no";' \
    "$OUT/report.json")"
{
    echo "# #181 D, $(date -Is): eta_load_compare.sh exit $rc, $((end - start)) s"
    echo "parameters: PLANNED=100 CAPS='0:6 600:3 1200:6' GUARD=3 PERSONS=40 POOL=300 MINUTES=240"
    echo "deliverables missing:${missing:- none}"
    echo "experiment ended within the time limit (experimentend, 6 run ends): $ended"
    echo "settings restored: $([ -e "$OUT/settings-before.env" ] && echo "NO - run with --restore" || echo yes)"
} | tee "$OUT/summary.txt"
(cd "$OUT" && sha256sum -- * > SHA256SUMS 2>/dev/null)
if [ -n "$missing" ] || [ "$ended" != yes ]; then
    [ "$rc" = 0 ] && rc=5
fi
exit "$rc"
