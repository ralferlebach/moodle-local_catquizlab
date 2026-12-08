#!/bin/bash
# Resource preflight of a CI job (#188 AK04): memory (cgroup limit and what is available), CPUs, disk space and inodes of
# the work directory, and the browser and database the job needs — checked before anything is installed, so that a job
# on a machine too small ends at once with the reason, instead of an OOM kill or ENOSPC an hour in that a blind rerun
# repeats. The findings are written to $PREFLIGHT_REPORT (JSON) before the job ends, failed or not.
#
#   preflight.sh [--min-mem-mib N] [--min-disk-mib N] [--min-inodes N] [--min-cpus N] [--dir D] [--browser PATH]
#                [--db pgsql|mariadb|none]
#
# Exit codes: 0 fine; 70 too little memory (OOM ahead); 71 too little disk (ENOSPC ahead); 72 too few inodes;
# 73 too few CPUs; 74 browser missing; 75 database missing. For the smoke test the measured values can be replaced:
# PREFLIGHT_FAKE_MEM_MIB, PREFLIGHT_FAKE_DISK_MIB, PREFLIGHT_FAKE_INODES, PREFLIGHT_FAKE_CPUS.
set -uo pipefail

min_mem=2048
min_disk=4096
min_inodes=100000
min_cpus=2
dir="${GITHUB_WORKSPACE:-$PWD}"
browser=""
db=none
while [ $# -gt 0 ]; do
    case "$1" in
        --min-mem-mib) min_mem="$2"; shift 2 ;;
        --min-disk-mib) min_disk="$2"; shift 2 ;;
        --min-inodes) min_inodes="$2"; shift 2 ;;
        --min-cpus) min_cpus="$2"; shift 2 ;;
        --dir) dir="$2"; shift 2 ;;
        --browser) browser="$2"; shift 2 ;;
        --db) db="$2"; shift 2 ;;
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

code=0
reason=""
fail() {
    if [ "$code" -eq 0 ]; then
        code="$1"
        reason="$2"
    fi
    echo "preflight: $2" >&2
}
[ "$mem" -ge "$min_mem" ] || fail 70 "memory ${mem} MiB < ${min_mem} MiB: an OOM kill ahead, not started"
[ "$disk" -ge "$min_disk" ] || fail 71 "disk ${disk} MiB free in ${dir} < ${min_disk} MiB: ENOSPC ahead, not started"
[ "$inodes" -ge "$min_inodes" ] || fail 72 "inodes ${inodes} free < ${min_inodes}"
[ "$cpus" -ge "$min_cpus" ] || fail 73 "CPUs ${cpus} < ${min_cpus}"
if [ -n "$browser" ] && [ ! -x "$browser" ]; then
    fail 74 "browser ${browser} missing"
fi
case "$db" in
    pgsql) command -v psql >/dev/null 2>&1 || command -v pg_isready >/dev/null 2>&1 || fail 75 "PostgreSQL client missing" ;;
    mariadb) command -v mariadb >/dev/null 2>&1 || command -v mysql >/dev/null 2>&1 || fail 75 "MariaDB client missing" ;;
esac

printf '{"memmib": %s, "cgrouplimitmib": %s, "diskmib": %s, "inodes": %s, "cpus": %s, "dir": "%s", "browser": "%s", "db": "%s", "code": %s, "reason": "%s"}\n' \
    "$mem" "${cg_limit:-null}" "$disk" "$inodes" "$cpus" "$dir" "$browser" "$db" "$code" "$reason" > "$report"
if [ "$code" -eq 0 ]; then
    echo "preflight: ${mem} MiB memory, ${disk} MiB disk, ${inodes} inodes, ${cpus} CPUs — fine"
fi
exit "$code"
