#!/bin/bash
# Smoke test of the resource preflight and the owned cleanup (#188 DoD03): ENOSPC and OOM simulated, the job's own
# processes stopped and another's left alone, the evidence kept before the cleanup. No Moodle, no browser, seconds.
#
#   bash .github/scripts/test_preflight.sh
set -uo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
work="$(mktemp -d)"
trap 'rm -rf -- "${work:?}"' EXIT
fails=0
check() {
    local want="$1" name="$2"
    shift 2
    "$@" > "$work/out.txt" 2>&1
    local got=$?
    if [ "$got" = "$want" ]; then
        echo "ok   $name (exit $got)"
    else
        echo "FAIL $name: exit $got, expected $want"; cat "$work/out.txt"
        fails=$((fails + 1))
    fi
}
export PREFLIGHT_REPORT="$work/preflight.json"
check 0 "a machine with room" env PREFLIGHT_FAKE_MEM_MIB=8000 PREFLIGHT_FAKE_DISK_MIB=20000 PREFLIGHT_FAKE_CPUS=4 \
    bash "$here/preflight.sh" --dir "$work" --min-mem-mib 3072 --min-disk-mib 6144
check 70 "OOM ahead (simulated: 1 GiB)" env PREFLIGHT_FAKE_MEM_MIB=1024 PREFLIGHT_FAKE_DISK_MIB=20000 \
    bash "$here/preflight.sh" --dir "$work" --min-mem-mib 3072
grep -q '"code": 70' "$PREFLIGHT_REPORT" && echo "ok   the OOM report is written before the job ends" \
    || { echo "FAIL no report"; fails=$((fails + 1)); }
check 71 "ENOSPC ahead (simulated: 100 MiB)" env PREFLIGHT_FAKE_MEM_MIB=8000 PREFLIGHT_FAKE_DISK_MIB=100 \
    bash "$here/preflight.sh" --dir "$work" --min-disk-mib 6144
check 72 "no inodes (simulated)" env PREFLIGHT_FAKE_MEM_MIB=8000 PREFLIGHT_FAKE_DISK_MIB=20000 PREFLIGHT_FAKE_INODES=10 \
    bash "$here/preflight.sh" --dir "$work"
check 73 "one CPU (simulated)" env PREFLIGHT_FAKE_MEM_MIB=8000 PREFLIGHT_FAKE_DISK_MIB=20000 PREFLIGHT_FAKE_CPUS=1 \
    bash "$here/preflight.sh" --dir "$work"
check 74 "browser missing" env PREFLIGHT_FAKE_MEM_MIB=8000 PREFLIGHT_FAKE_DISK_MIB=20000 \
    bash "$here/preflight.sh" --dir "$work" --browser "$work/no-chrome"

# The owned cleanup: two processes of this job recorded, one of them gone and its pid "reused" by an unrelated one
# (simulated with a wrong start time); the evidence copied first.
mkdir -p "$work/pids" "$work/evidence"
sleep 300 &
mine=$!
sleep 300 &
other=$!
bash "$here/own-process.sh" "$work/pids" "$mine"
echo "$other 1" > "$work/pids/$other.pid"
echo "the log of a failed run" > "$work/job.log"
echo "$work/job.log" > "$work/evidence-list.txt"
mkdir -p "$work/tmp/x"
OWNED_EVIDENCE="$work/evidence-list.txt" OWNED_EVIDENCE_DIR="$work/evidence" \
    bash "$here/owned-cleanup.sh" "$work/pids" "$work/tmp" > "$work/cleanup.txt" 2>&1
sleep 0.5
if kill -0 "$mine" 2>/dev/null; then echo "FAIL the job's own process still runs"; fails=$((fails + 1));
else echo "ok   the job's own process stopped"; fi
if kill -0 "$other" 2>/dev/null; then echo "ok   a pid now another process's left alone";
else echo "FAIL another process was stopped"; fails=$((fails + 1)); fi
kill "$other" 2>/dev/null
[ -s "$work/evidence/job.log" ] && echo "ok   the evidence kept before the cleanup" \
    || { echo "FAIL evidence lost"; fails=$((fails + 1)); }
[ ! -e "$work/tmp" ] && echo "ok   the job's temporary directory removed" \
    || { echo "FAIL temporary directory left"; fails=$((fails + 1)); }
wait 2>/dev/null
if [ "$fails" -gt 0 ]; then
    echo "$fails failure(s)"
    exit 1
fi
echo "preflight and cleanup smoke: all passed"
