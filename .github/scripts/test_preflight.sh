#!/bin/bash
# Smoke test of the resource preflight and the owned cleanup (#188 DoD03): ENOSPC and OOM simulated, the job's own
# processes stopped and another's left alone, the evidence kept before the cleanup; parallel jobs counted against each
# other; the resume after a preflight error and after an evidence copy that ran out of room (artifact error), without
# losing or copying anything twice; a process and lock dump of a hanging step before it is stopped, and the stall watch
# on a CLI call that does not return (restart_changed, 0.7.98). No Moodle, no browser, no database, seconds.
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
# 0.8.0 (#188 AK04): the test web server is checked before a real test runs against it.
check 76 "web server not answering" env PREFLIGHT_FAKE_MEM_MIB=8000 PREFLIGHT_FAKE_DISK_MIB=20000 \
    bash "$here/preflight.sh" --dir "$work" --web "http://127.0.0.1:9/login/index.php"
grep -q '"code": 76' "$PREFLIGHT_REPORT" && echo "ok   the web server's absence is in the report" \
    || { echo "FAIL no report of the web server"; fails=$((fails + 1)); }
echo '<html></html>' > "$work/login.html"
check 0 "web server answering" env PREFLIGHT_FAKE_MEM_MIB=8000 PREFLIGHT_FAKE_DISK_MIB=20000 \
    bash "$here/preflight.sh" --dir "$work" --web "file://$work/login.html"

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
ok() { echo "ok   $1"; }
bad() { echo "FAIL $1"; fails=$((fails + 1)); }

# Parallel jobs on one machine: a running job's claim counts, an ended job's claim does not and is removed.
ledger="$work/ledger"
mkdir -p "$ledger"
sleep 300 &
peer=$!
bash -c 'exit 0' &
gone=$!
wait "$gone"
echo "$peer $(awk '{print $22}' "/proc/$peer/stat") 6000 1000 $(df -P "$work" | awk 'NR == 2 {print $6}')" > "$ledger/$peer.claim"
echo "$gone 12345 6000 1000 /" > "$ledger/$gone.claim"
check 70 "a job beside it holds 6000 of 8000 MiB (parallel load)" env PREFLIGHT_FAKE_MEM_MIB=8000 \
    PREFLIGHT_FAKE_DISK_MIB=20000 PREFLIGHT_LEDGER="$ledger" bash "$here/preflight.sh" --dir "$work" --min-mem-mib 3072
grep -q '"othersmemmib": 6000' "$PREFLIGHT_REPORT" && ok "the claim beside it is in the report" \
    || bad "claim not reported"
[ ! -e "$ledger/$gone.claim" ] && ok "the claim of an ended job is removed" || bad "stale claim kept"
kill "$peer" 2>/dev/null
wait "$peer" 2>/dev/null
check 0 "the job beside it ended: its claim no longer counts" env PREFLIGHT_FAKE_MEM_MIB=8000 \
    PREFLIGHT_FAKE_DISK_MIB=20000 PREFLIGHT_LEDGER="$ledger" bash "$here/preflight.sh" --dir "$work" --min-mem-mib 3072 \
    --owner $$
[ -s "$ledger/$$.claim" ] && ok "a job that passed records its own claim" || bad "no own claim"

# Resume after a preflight error: the failed attempt and the passed one, both in the history; nothing installed between.
export PREFLIGHT_REPORT="$work/resume/preflight.json"
mkdir -p "$work/resume"
check 71 "attempt 1: ENOSPC ahead (simulated)" env PREFLIGHT_FAKE_MEM_MIB=8000 PREFLIGHT_FAKE_DISK_MIB=100 \
    bash "$here/preflight.sh" --dir "$work" --min-disk-mib 6144
check 0 "attempt 2, after space was freed: resumed" env PREFLIGHT_FAKE_MEM_MIB=8000 PREFLIGHT_FAKE_DISK_MIB=20000 \
    bash "$here/preflight.sh" --dir "$work" --min-disk-mib 6144
codes=$(sed -n 's/.*"code": \([0-9]*\).*/\1/p' "$work/resume/preflight-history.jsonl" | tr '\n' ' ')
[ "$codes" = "71 0 " ] && ok "the history shows the failed and the resumed attempt ($codes)" \
    || bad "history: '$codes'"

# Evidence before cleanup, when the disk is full (artifact error): nothing lost, the temporary directory kept, then
# resumed — only what was missing copied.
mkdir -p "$work/run2/tmp/logs" "$work/run2/pids"
seq 1 300000 > "$work/run2/tmp/logs/server.log"
echo "Test timeout of 1800000ms exceeded." >> "$work/run2/tmp/logs/server.log"
echo "small" > "$work/run2/tmp/result.txt"
printf '%s\n' "$work/run2/tmp/result.txt" "$work/run2/tmp/logs" "$work/run2/tmp/not-there.txt" > "$work/run2/list.txt"
before=$(sha256sum < "$work/run2/tmp/logs/server.log")
check 3 "evidence copy with 1 MiB left (simulated ENOSPC): the 2 MiB log pending, not lost" env EVIDENCE_FAKE_FREE_MIB=1 \
    bash "$here/evidence-rescue.sh" "$work/run2/list.txt" "$work/run2/evidence" --reserve-mib 0
grep -q "^saved.*result.txt" "$work/run2/evidence/INDEX.tsv" && ok "what fits is saved" || bad "small file not saved"
grep -q "server.log" "$work/run2/evidence/PENDING.tsv" && ok "the file that did not fit is listed as pending" \
    || bad "pending list"
grep -q "^pending.*$(cut -c1-64 <<<"$before")" "$work/run2/evidence/INDEX.tsv" \
    && ok "its size and SHA-256 are recorded" || bad "no checksum of the pending file"
grep -q "1800000ms" "$work/run2/evidence/pending-tails/server.log.tail" 2>/dev/null \
    && ok "its last lines (the reason of the failure) are kept" || bad "no tail"
grep -q "^missing" "$work/run2/evidence/INDEX.tsv" && ok "a named file that is not there is said as such" \
    || bad "missing file not recorded"
OWNED_EVIDENCE="$work/run2/list.txt" OWNED_EVIDENCE_DIR="$work/run2/evidence" EVIDENCE_FAKE_FREE_MIB=1 \
    bash "$here/owned-cleanup.sh" "$work/run2/pids" "$work/run2/tmp" > "$work/cleanup2.txt" 2>&1
got=$?
[ "$got" = 3 ] && [ -d "$work/run2/tmp" ] && ok "cleanup keeps the temporary directory while evidence is pending (exit 3)" \
    || { bad "cleanup removed pending evidence (exit $got)"; cat "$work/cleanup2.txt"; }
[ "$(sha256sum < "$work/run2/tmp/logs/server.log")" = "$before" ] && ok "the source is unchanged" || bad "source changed"
touch -d '2001-01-01' "$work/run2/evidence/result.txt"
check 0 "resumed with room: the rest copied" bash "$here/evidence-rescue.sh" "$work/run2/list.txt" "$work/run2/evidence"
[ "$(sha256sum < "$work/run2/evidence/logs/server.log")" = "$before" ] && ok "the copy is the file" || bad "copy differs"
[ "$(date -r "$work/run2/evidence/result.txt" +%Y)" = 2001 ] && ok "what was already saved is not copied again" \
    || bad "saved file copied again"
[ ! -e "$work/run2/evidence/PENDING.tsv" ] && ok "nothing pending any more" || bad "pending list left"
OWNED_EVIDENCE="$work/run2/list.txt" OWNED_EVIDENCE_DIR="$work/run2/evidence" \
    bash "$here/owned-cleanup.sh" "$work/run2/pids" "$work/run2/tmp" > "$work/cleanup3.txt" 2>&1
got=$?
[ "$got" = 0 ] && [ ! -e "$work/run2/tmp" ] && ok "with the evidence secured the temporary directory goes" \
    || bad "cleanup after resume: exit $got"

# A hanging step: its process still runs at the cleanup. The dump comes first, then the process is stopped — one that
# ignores TERM as well (KILL after 5 s), the same process only.
mkdir -p "$work/run3/pids"
python3 -c 'import signal, time; signal.signal(signal.SIGTERM, signal.SIG_IGN); time.sleep(300)' &
stuck=$!
disown "$stuck"
sleep 0.3
bash "$here/own-process.sh" "$work/run3/pids" "$stuck"
OWNED_HANG_DUMP="$work/run3/hang.txt" OWNED_HANG_ARGS="--match python3" \
    bash "$here/owned-cleanup.sh" "$work/run3/pids" > "$work/cleanup4.txt" 2>&1
grep -q "owned process(es) still running at cleanup: $stuck:" "$work/run3/hang.txt" \
    && grep -q "^-- pid $stuck:" "$work/run3/hang.txt" && ok "the hanging process is dumped (state, wait channel) before it is stopped" \
    || { bad "no dump before the stop"; cat "$work/run3/hang.txt" 2>/dev/null | head -20; }
sleep 0.3
kill -0 "$stuck" 2>/dev/null && { bad "a process that ignores TERM still runs"; kill -KILL "$stuck"; } \
    || ok "a process that ignores TERM is stopped (KILL after 5 s)"

# The stall watch: a catquizlab CLI call that does not return (as restart_changed's in 0.7.98) is dumped once, with
# its command line; the watch ends on its own.
bash -c 'exec -a "php /w/moodle/local/catquizlab/cli/seed_restart.php --stalled" sleep 30' &
cli=$!
HANG_WATCH_INTERVAL=1 timeout 30 bash "$here/hang-watch.sh" --out "$work/run4/watch.txt" --cli-seconds 1 \
    --max-seconds 5 --match 'seed_restart' > /dev/null 2>&1
got=$?
kill "$cli" 2>/dev/null
[ "$got" = 0 ] && ok "the watch ends by itself (bounded, exit 0)" || bad "watch exit $got"
[ "$(grep -c "CLI pid $cli running" "$work/run4/watch.txt")" = 1 ] && grep -q "seed_restart.php --stalled" "$work/run4/watch.txt" \
    && ok "a CLI call running too long is dumped once, with its command line" \
    || { bad "stall not dumped once"; head -30 "$work/run4/watch.txt"; }
sleep 1 &
dead=$!
wait "$dead"
HANG_WATCH_INTERVAL=1 timeout 10 bash "$here/hang-watch.sh" --out "$work/run4/watch2.txt" --parent "$dead" \
    --max-seconds 600 > /dev/null 2>&1
grep -q "parent $dead ended" "$work/run4/watch2.txt" && ok "the watch ends with the job it watches" \
    || bad "watch kept running without its parent"

wait 2>/dev/null
if [ "$fails" -gt 0 ]; then
    echo "$fails failure(s)"
    exit 1
fi
echo "preflight and cleanup smoke: all passed"
