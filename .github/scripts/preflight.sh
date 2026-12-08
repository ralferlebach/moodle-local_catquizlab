#!/bin/bash
# Resource preflight of a CI job (#188 AK04): memory (cgroup limit and what is available), CPUs, disk space and inodes of
# the work directory, and the browser and database the job needs — checked before anything is installed, so that a job
# on a machine too small ends at once with the reason, instead of an OOM kill or ENOSPC an hour in that a blind rerun
# repeats. The findings are written to $PREFLIGHT_REPORT (JSON) before the job ends, failed or not.
#
#   preflight.sh [--min-mem-mib N] [--min-disk-mib N] [--min-inodes N] [--min-cpus N] [--dir D] [--browser PATH]
#                [--db pgsql|mariadb|none] [--web URL] [--ledger DIR] [--owner PID]
#
# --web URL: the test web server must answer that URL (HTTP 2xx/3xx within 10 s) before a real test starts against it;
# a measurement of 100 minutes started on a web server that is not there measures nothing (#181 DoD06, 08.12.2026).
#
# Parallel jobs on one machine (the local mirror of the gate; a self-hosted runner): with --ledger (or
# $PREFLIGHT_LEDGER) every job that passed records its claim (memory, disk) under its owner's pid and start time, and
# the next job counts the claims of the jobs still running against what it measures — two jobs started at once no
# longer both see the same free memory. A claim whose owner has ended is not counted and is removed. On a GitHub runner
# (one job per machine) no ledger is set and nothing changes.
#
# Resume: every result is also appended to $PREFLIGHT_HISTORY (default: the report with -history.jsonl), so that a job
# re-run after a preflight failure shows the failed attempt and the passed one; the preflight runs before anything is
# installed, so a re-run installs nothing twice.
#
# Exit codes: 0 fine; 70 too little memory (OOM ahead); 71 too little disk (ENOSPC ahead); 72 too few inodes;
# 73 too few CPUs; 74 browser missing; 75 database missing; 76 web server not answering. For the smoke test the measured values can be replaced:
# PREFLIGHT_FAKE_MEM_MIB, PREFLIGHT_FAKE_DISK_MIB, PREFLIGHT_FAKE_INODES, PREFLIGHT_FAKE_CPUS.
set -uo pipefail

min_mem=2048
min_disk=4096
min_inodes=100000
min_cpus=2
dir="${GITHUB_WORKSPACE:-$PWD}"
browser=""
db=none
web=""
ledger="${PREFLIGHT_LEDGER:-}"
owner="${PPID}"
while [ $# -gt 0 ]; do
    case "$1" in
        --min-mem-mib) min_mem="$2"; shift 2 ;;
        --min-disk-mib) min_disk="$2"; shift 2 ;;
        --min-inodes) min_inodes="$2"; shift 2 ;;
        --min-cpus) min_cpus="$2"; shift 2 ;;
        --dir) dir="$2"; shift 2 ;;
        --browser) browser="$2"; shift 2 ;;
        --db) db="$2"; shift 2 ;;
        --web) web="$2"; shift 2 ;;
        --ledger) ledger="$2"; shift 2 ;;
        --owner) owner="$2"; shift 2 ;;
        *) echo "preflight: unknown argument $1" >&2; exit 2 ;;
    esac
done
report="${PREFLIGHT_REPORT:-preflight.json}"

# Memory: the smaller of the cgroup limit and what the kernel says is available.
mem_avail=$(awk '/^MemAvailable:/ {print int($2 / 1024)}' /proc/meminfo 2>/dev/null || echo 0)
cg_limit=""
for f in /sys/fs/cgroup/memory.max /sys/fs/cgroup/memory/memory.limit_in_bytes; do
    if [ -r "$f" ]; then
        v=$(cat "$f")
        if [ "$v" != max ] && [ "$v" -lt 9000000000000000000 ] 2>/dev/null; then
            cg_limit=$((v / 1048576))
        fi
        break
    fi
done
mem=$mem_avail
if [ -n "$cg_limit" ] && [ "$cg_limit" -lt "$mem" ]; then
    mem=$cg_limit
fi
mem="${PREFLIGHT_FAKE_MEM_MIB:-$mem}"
mkdir -p "$dir"
disk=$(df -Pm "$dir" | awk 'NR == 2 {print $4}')
disk="${PREFLIGHT_FAKE_DISK_MIB:-$disk}"
inodes=$(df -Pi "$dir" | awk 'NR == 2 {print $4}')
case "$inodes" in ''|-|*[!0-9]*) inodes=999999999 ;; esac
inodes="${PREFLIGHT_FAKE_INODES:-$inodes}"
cpus=$(nproc 2>/dev/null || echo 1)
cpus="${PREFLIGHT_FAKE_CPUS:-$cpus}"

# What the other jobs still running here have claimed (only with a ledger).
others_mem=0
others_disk=0
mount=$(df -P "$dir" | awk 'NR == 2 {print $6}')
if [ -n "$ledger" ]; then
    mkdir -p "$ledger"
    for f in "$ledger"/*.claim; do
        [ -e "$f" ] || continue
        read -r cpid cstart cmem cdisk cmount < "$f" || true
        case "$cpid$cstart$cmem$cdisk" in ''|*[!0-9]*) rm -f -- "$f"; continue ;; esac
        if [ "$cpid" = "$owner" ]; then continue; fi
        if [ "$(awk '{print $22}' "/proc/$cpid/stat" 2>/dev/null)" != "$cstart" ]; then
            rm -f -- "$f"   # its job has ended: the claim is free
            continue
        fi
        others_mem=$((others_mem + cmem))
        [ "$cmount" = "$mount" ] && others_disk=$((others_disk + cdisk))
    done
    mem=$((mem - others_mem))
    disk=$((disk - others_disk))
fi

code=0
reason=""
fail() {
    if [ "$code" -eq 0 ]; then
        code="$1"
        reason="$2"
    fi
    echo "preflight: $2" >&2
}
[ "$mem" -ge "$min_mem" ] || fail 70 "memory ${mem} MiB < ${min_mem} MiB (${others_mem} MiB claimed by jobs running beside it): an OOM kill ahead, not started"
[ "$disk" -ge "$min_disk" ] || fail 71 "disk ${disk} MiB free in ${dir} < ${min_disk} MiB (${others_disk} MiB claimed beside it): ENOSPC ahead, not started"
[ "$inodes" -ge "$min_inodes" ] || fail 72 "inodes ${inodes} free < ${min_inodes}"
[ "$cpus" -ge "$min_cpus" ] || fail 73 "CPUs ${cpus} < ${min_cpus}"
if [ -n "$browser" ] && [ ! -x "$browser" ]; then
    fail 74 "browser ${browser} missing"
fi
case "$db" in
    pgsql) command -v psql >/dev/null 2>&1 || command -v pg_isready >/dev/null 2>&1 || fail 75 "PostgreSQL client missing" ;;
    mariadb) command -v mariadb >/dev/null 2>&1 || command -v mysql >/dev/null 2>&1 || fail 75 "MariaDB client missing" ;;
esac
if [ -n "$web" ] && ! curl -fsS -L --max-time 10 -o /dev/null "$web" 2>/dev/null; then
    fail 76 "web server not answering at ${web}: the test would run into nothing, not started"
fi

line=$(printf '{"time": "%s", "memmib": %s, "cgrouplimitmib": %s, "diskmib": %s, "inodes": %s, "cpus": %s, "othersmemmib": %s, "othersdiskmib": %s, "dir": "%s", "browser": "%s", "db": "%s", "web": "%s", "code": %s, "reason": "%s"}' \
    "$(date -u +%FT%TZ)" "$mem" "${cg_limit:-null}" "$disk" "$inodes" "$cpus" "$others_mem" "$others_disk" "$dir" "$browser" \
    "$db" "$web" "$code" "$reason")
echo "$line" > "$report"
echo "$line" >> "${PREFLIGHT_HISTORY:-${report%.json}-history.jsonl}"
if [ "$code" -eq 0 ] && [ -n "$ledger" ] && [ -r "/proc/$owner/stat" ]; then
    printf '%s %s %s %s %s\n' "$owner" "$(awk '{print $22}' "/proc/$owner/stat")" "$min_mem" "$min_disk" "$mount" \
        > "$ledger/$owner.claim"
fi
if [ "$code" -eq 0 ]; then
    echo "preflight: ${mem} MiB memory, ${disk} MiB disk, ${inodes} inodes, ${cpus} CPUs — fine"
fi
exit "$code"
