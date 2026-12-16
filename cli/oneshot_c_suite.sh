#!/usr/bin/env bash
# #185 C (2026120900): the full PHPUnit suite of local_catquizlab ("B": CATQUIZLAB_D2_ANALYZE=0, no ANALYZE after the
# 9 000/50 000-sitting fixtures) three times against PostgreSQL 16 and three times against PostgreSQL 17.12, on an
# isolated Moodle 5.3 development tree. One call, run as the web server user from a directory it may enter:
#
#     MOODLE_ROOT=/srv/cql-dev53/moodle OUT=/srv/cql-dev53/c-run \
#     RESEARCH_DBHOST=... RESEARCH_DBPORT=... RESEARCH_DBNAME=... RESEARCH_PREFIX=... RESEARCH_DATAROOT=... \
#     C_PG16_HOST=... C_PG16_PORT=... C_PG16_DB=... C_PG16_USER=... C_PG16_PASS=... C_PG16_DATAROOT=... \
#     C_PG17_HOST=... C_PG17_PORT=... C_PG17_DB=... C_PG17_USER=... C_PG17_PASS=... C_PG17_DATAROOT=... \
#     bash local/catquizlab/cli/oneshot_c_suite.sh [--preflight-only]
#
# The tree's config.php takes PHPUnit's database and dataroot from the environment (docs/dev/einmalaufruf-c-d.md):
# this script sets CQL_C_PGHOST, CQL_C_PGPORT, CQL_C_PGDB, CQL_C_PGUSER, CQL_C_PGPASS and CQL_C_DATAROOT per target.
# It changes no file and no setting; it writes only to OUT and to the two PHPUnit databases and dataroots named.
#
# Preflight, before anything is written to a database (exit 3 on any failure, nothing run):
# - every variable set; OUT new or empty;
# - per target, read back from config.php under that environment (cli/isolation_check.php): PHPUnit's host, port and
#   database are the target's, and none of them is the research instance's database or the site's; PHPUnit's dataroot
#   is the target's, outside the research dataroot, and the two targets differ;
# - the servers: PostgreSQL 16.x and exactly 17.12 (SHOW server_version);
# - room: 10 GB free in OUT and in each dataroot, 3 GB of memory available, load below the CPU count.
# Then per target the PHPUnit environment is initialised (admin/tool/phpunit/cli/init.php), and the six runs follow in
# the order pg16 #1, pg17 #1, pg16 #2, pg17 #2, pg16 #3, pg17 #3 (alternating, so a drift of the host does not fall on
# one server). Each run: its raw log, JUnit report, exit status, start, end and load before and after; resources.log
# samples load, memory and PHP/PostgreSQL processes every 30 s throughout. summary.txt and SHA256SUMS at the end.
# Exit 0 when all six runs ended with status 0, 1 when one did not, 3 when the preflight refused, 4 when a PHPUnit
# environment could not be initialised (no run started).
set -u
PREFLIGHT_ONLY=0
[ "${1:-}" = "--preflight-only" ] && PREFLIGHT_ONLY=1

fail() { echo "oneshot_c_suite: $*" >&2; exit 3; }
need=(MOODLE_ROOT OUT RESEARCH_DBHOST RESEARCH_DBPORT RESEARCH_DBNAME RESEARCH_PREFIX RESEARCH_DATAROOT)
for t in PG16 PG17; do
    for k in HOST PORT DB USER PASS DATAROOT; do need+=("C_${t}_$k"); done
done
for v in "${need[@]}"; do
    [ -n "${!v:-}" ] || fail "$v is not set"
done
[ -f "$MOODLE_ROOT/config.php" ] || fail "no config.php in $MOODLE_ROOT"
if [ -e "$OUT" ] && [ -n "$(ls -A "$OUT" 2>/dev/null)" ]; then
    fail "$OUT is not empty: one call, one directory"
fi
mkdir -p "$OUT" || fail "cannot create $OUT"
PLUGIN="$MOODLE_ROOT/local/catquizlab"
[ -d "$PLUGIN" ] || PLUGIN="$MOODLE_ROOT/public/local/catquizlab"
CHECK="$PLUGIN/cli/isolation_check.php"
[ -f "$CHECK" ] || fail "local_catquizlab not found under $MOODLE_ROOT"
LOG="$OUT/preflight.txt"
: > "$LOG"
note() { echo "$*" | tee -a "$LOG"; }

target_env() { # PG16|PG17: the environment config.php reads
    local t="$1" h p d u w x
    h="C_${t}_HOST"; p="C_${t}_PORT"; d="C_${t}_DB"; u="C_${t}_USER"; w="C_${t}_PASS"; x="C_${t}_DATAROOT"
    export CQL_C_PGHOST="${!h}" CQL_C_PGPORT="${!p}" CQL_C_PGDB="${!d}" CQL_C_PGUSER="${!u}" CQL_C_PGPASS="${!w}" \
        CQL_C_DATAROOT="${!x}"
}
inside() { # is $1 the same as or inside $2
    local a b
    a="$(realpath -m "$1")"; b="$(realpath -m "$2")"
    [ "$a" = "$b" ] || [ "${a#"$b"/}" != "$a" ]
}
free_gb() { df -Pk "$1" 2>/dev/null | awk 'NR==2 {print int($4/1048576)}'; }

note "# #185 C preflight, $(date -Is), host $(hostname)"
note "MOODLE_ROOT=$MOODLE_ROOT OUT=$OUT"
[ "$(realpath -m "$C_PG16_DATAROOT")" != "$(realpath -m "$C_PG17_DATAROOT")" ] || fail "both targets name one dataroot"
for t in PG16 PG17; do
    target_env "$t"
    json="$(cd "$MOODLE_ROOT" && php "$CHECK")" || fail "$t: config.php could not be read"
    echo "$json" > "$OUT/config-$t.json"
    got="$(php -r '$j = json_decode($argv[1], true); $p = $j["phpunit"]; $s = $j["site"];
        echo implode("\t", [$p["dbtype"], $p["dbhost"], $p["dbport"], $p["dbname"], $p["dataroot"], $p["prefix"],
            $s["dbhost"], $s["dbport"], $s["dbname"], $s["dataroot"]]);' "$json")"
    IFS=$'\t' read -r ptype phost pport pdb pdata pprefix shost sport sdb sdata <<< "$got"
    [ "$ptype" = pgsql ] || fail "$t: PHPUnit's database type is '$ptype', not pgsql"
    [ "$phost:$pport/$pdb" = "$CQL_C_PGHOST:$CQL_C_PGPORT/$CQL_C_PGDB" ] \
        || fail "$t: config.php does not take PHPUnit's database from the environment (got $phost:$pport/$pdb)"
    [ "$(realpath -m "$pdata")" = "$(realpath -m "$CQL_C_DATAROOT")" ] \
        || fail "$t: config.php does not take PHPUnit's dataroot from the environment (got $pdata)"
    [ -n "$pprefix" ] || fail "$t: no phpunit_prefix"
    if [ "$phost:$pport/$pdb" = "$RESEARCH_DBHOST:$RESEARCH_DBPORT/$RESEARCH_DBNAME" ]; then
        fail "$t: PHPUnit's database is the research instance's"
    fi
    if [ "$phost:$pport/$pdb" = "$shost:$sport/$sdb" ]; then
        fail "$t: PHPUnit's database is the site's own; use a database of its own"
    fi
    if inside "$pdata" "$RESEARCH_DATAROOT" || inside "$RESEARCH_DATAROOT" "$pdata"; then
        fail "$t: PHPUnit's dataroot overlaps the research dataroot"
    fi
    if inside "$pdata" "$sdata"; then
        note "$t: note - PHPUnit's dataroot lies inside the site's dataroot ($sdata)"
    fi
    version="$(PGPASSWORD="$CQL_C_PGPASS" psql -X -h "$CQL_C_PGHOST" -p "$CQL_C_PGPORT" -U "$CQL_C_PGUSER" \
        -d "$CQL_C_PGDB" -tAc 'SHOW server_version' 2>/dev/null | head -1 | awk '{print $1}')"
    [ -n "$version" ] || fail "$t: no answer from $CQL_C_PGHOST:$CQL_C_PGPORT/$CQL_C_PGDB (psql)"
    case "$t:$version" in
        PG16:16.*|PG17:17.12) ;;
        PG16:*) fail "$t: the server is PostgreSQL $version, approved is 16.x" ;;
        *) fail "$t: the server is PostgreSQL $version, approved is exactly 17.12" ;;
    esac
    echo "$version" > "$OUT/server-$t.txt"
    mkdir -p "$CQL_C_DATAROOT" || fail "$t: cannot create $CQL_C_DATAROOT"
    [ "$(free_gb "$CQL_C_DATAROOT")" -ge 10 ] || fail "$t: less than 10 GB free for $CQL_C_DATAROOT"
    note "$t: PostgreSQL $version at $phost:$pport/$pdb, prefix $pprefix, dataroot $pdata - isolated"
done
[ "$(free_gb "$OUT")" -ge 10 ] || fail "less than 10 GB free in $OUT"
mem=$(awk '/MemAvailable/ {print int($2/1048576)}' /proc/meminfo)
[ "$mem" -ge 3 ] || fail "only $mem GB of memory available (3 GB needed)"
load=$(cut -d' ' -f1 /proc/loadavg); cpus=$(nproc)
awk -v l="$load" -v c="$cpus" 'BEGIN {exit !(l < c)}' || fail "load $load is not below the CPU count $cpus"
note "host: $cpus CPUs, $mem GB available, load $load"
{
    echo "date: $(date -Is)"
    php -v | head -1
    php -r 'include $argv[1]; echo "moodle: $release ($version)\n";' "$MOODLE_ROOT/version.php" 2>/dev/null \
        || php -r 'include $argv[1]; echo "moodle: $release ($version)\n";' "$MOODLE_ROOT/public/version.php"
    for v in "$PLUGIN" "$PLUGIN/../catquiz" "$PLUGIN/../../mod/adaptivequiz"; do
        [ -f "$v/version.php" ] && php -r '$plugin = new stdClass(); include $argv[1];
            echo $plugin->component, ": ", $plugin->version, " ", $plugin->release ?? "", "\n";' "$v/version.php"
    done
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
    sha256sum "$PLUGIN/version.php" "$0"
} > "$OUT/versions.txt" 2>&1
note "versions: $OUT/versions.txt"
note "preflight: PASS"
[ "$PREFLIGHT_ONLY" = 1 ] && exit 0

# Resources every 30 s while this runs.
(
    while :; do
        printf '%s load=%s memavail_mb=%s php=%s postgres=%s\n' "$(date +%s)" "$(cut -d' ' -f1-3 /proc/loadavg)" \
            "$(awk '/MemAvailable/ {print int($2/1024)}' /proc/meminfo)" "$(pgrep -c php)" "$(pgrep -c postgres)"
        sleep 30
    done
) >> "$OUT/resources.log" 2>&1 &
SAMPLER=$!
trap 'kill "$SAMPLER" 2>/dev/null' EXIT

cd "$MOODLE_ROOT" || exit 3
# Core's admin/ is under public/ on Moodle 5.1+ (the 5.3 tree C runs on); found where it is (15.12.2026: the run in the
# development environment stopped here with "Could not open input file").
INIT=admin/tool/phpunit/cli/init.php
[ -f "$INIT" ] || INIT=public/admin/tool/phpunit/cli/init.php
for t in PG16 PG17; do
    target_env "$t"
    start=$(date +%s)
    php "$INIT" > "$OUT/init-$t.log" 2>&1
    rc=$?
    echo "init $t rc=$rc $(( $(date +%s) - start ))s" | tee -a "$OUT/order.txt"
    # Not initialised is no measurement: stop before any run, said with its log.
    if [ "$rc" != 0 ]; then
        tail -5 "$OUT/init-$t.log"
        echo "init $t failed: no run started" | tee -a "$OUT/summary.txt"
        exit 4
    fi
done
rcall=0
n=0
for round in 1 2 3; do
    for t in PG16 PG17; do
        n=$((n + 1))
        target_env "$t"
        name="run$n-$t-$round"
        before="$(cut -d' ' -f1-3 /proc/loadavg)"
        start=$(date +%s)
        CATQUIZLAB_D2_ANALYZE=0 php vendor/bin/phpunit --testsuite local_catquizlab_testsuite \
            --log-junit "$OUT/$name.junit.xml" > "$OUT/$name.log" 2>&1
        rc=$?
        end=$(date +%s)
        [ "$rc" = 0 ] || rcall=1
        printf '%s %s rc=%s start=%s end=%s seconds=%s load_before=[%s] load_after=[%s]\n' "$name" \
            "$(cat "$OUT/server-$t.txt")" "$rc" "$start" "$end" "$((end - start))" "$before" \
            "$(cut -d' ' -f1-3 /proc/loadavg)" | tee -a "$OUT/order.txt"
        # The growth budget cells: 9 000 and 50 000 sittings.
        php -r '$x = @simplexml_load_file($argv[1]); if (!$x) { echo "  no JUnit report\n"; exit; }
            foreach ($x->xpath("//testcase[contains(@name, \"test_the_evaluation_is_bounded\")]") as $c) {
                $state = isset($c->failure) ? "FAILED" : (isset($c->error) ? "ERROR" : (isset($c->skipped) ? "SKIPPED" : "ok"));
                printf("  %s: %s (%.1f s)\n", $c["name"], $state, (float) $c["time"]);
            }' "$OUT/$name.junit.xml" | tee -a "$OUT/order.txt"
    done
done
{
    echo "# #185 C, $(date -Is): six full suite runs, CATQUIZLAB_D2_ANALYZE=0"
    cat "$OUT/order.txt"
    echo "all six with exit status 0: $([ "$rcall" = 0 ] && echo yes || echo no)"
} > "$OUT/summary.txt"
(cd "$OUT" && sha256sum -- * > SHA256SUMS 2>/dev/null)
exit "$rcall"
