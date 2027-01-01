#!/bin/bash
# A watch for stalls in an end-to-end job (#188 AK04), started in the background and recorded with own-process.sh, so
# that owned-cleanup.sh stops it: it dumps (hang-dump.sh) once per stall, and stops nothing.
#
#   (a) a catquizlab CLI script running longer than --cli-seconds (60): the restart_changed stall of the 0.7.98 gate
#       was a synchronous php CLI call that never returned; its process, wait channel, sockets and the database's
#       locks are what the next occurrence has to show;
#   (b) the web server's log silent for --silent-seconds (120) while a browser or worker run is active.
#
#   hang-watch.sh --out FILE [--cli-seconds N] [--log FILE] [--silent-seconds N] [--busy REGEX] [--max-dumps N]
#                 [--max-seconds N] [--parent PID] [hang-dump.sh options: --db --dbname --dbhost --dbuser --port]
#
# Bounded: it ends after --max-seconds (default 7200), when --parent has ended, or after --max-dumps dumps. It never
# waits for anything else.
set -uo pipefail
here="$(cd "$(dirname "$0")" && pwd)"

out=""
cli=60
log=""
silent=120
busy='playwright test|run_attempt\.js'
maxdumps=5
maxseconds=7200
parent=""
dumpargs=()
interval="${HANG_WATCH_INTERVAL:-10}"
while [ $# -gt 0 ]; do
    case "$1" in
        --out) out="$2"; shift 2 ;;
        --cli-seconds) cli="$2"; shift 2 ;;
        --log) log="$2"; dumpargs+=(--log "$2"); shift 2 ;;
        --silent-seconds) silent="$2"; shift 2 ;;
        --busy) busy="$2"; shift 2 ;;
        --max-dumps) maxdumps="$2"; shift 2 ;;
        --max-seconds) maxseconds="$2"; shift 2 ;;
        --parent) parent="$2"; shift 2 ;;
        --db|--dbname|--dbhost|--dbuser|--port|--match) dumpargs+=("$1" "$2"); shift 2 ;;
        *) echo "hang-watch: unknown argument $1" >&2; exit 2 ;;
    esac
done
[ -n "$out" ] || { echo "hang-watch: --out is required" >&2; exit 2; }
mkdir -p "$(dirname "$out")"
echo "== $(date -u +%FT%TZ) hang-watch started: CLI > ${cli}s, log ${log:-none} silent > ${silent}s, at most ${maxdumps} dumps, ${maxseconds}s" >> "$out"

start=$(date +%s)
dumps=0
seen=" "
quiet_until=0
while :; do
    now=$(date +%s)
    if [ $((now - start)) -ge "$maxseconds" ]; then echo "== $(date -u +%FT%TZ) hang-watch: time is up" >> "$out"; break; fi
    if [ -n "$parent" ] && ! kill -0 "$parent" 2>/dev/null; then echo "== $(date -u +%FT%TZ) hang-watch: parent $parent ended" >> "$out"; break; fi
    if [ "$dumps" -ge "$maxdumps" ]; then echo "== $(date -u +%FT%TZ) hang-watch: $dumps dumps, done" >> "$out"; break; fi
    for pid in $(pgrep -f 'php .*local/catquizlab/cli/[a-z_0-9]*\.php' 2>/dev/null); do
        et=$(ps -o etimes= -p "$pid" 2>/dev/null | tr -d ' ')
        [ -n "$et" ] && [ "$et" -ge "$cli" ] || continue
        case "$seen" in *" $pid "*) continue ;; esac
        seen="$seen$pid "
        dumps=$((dumps + 1))
        bash "$here/hang-dump.sh" --out "$out" "${dumpargs[@]}" \
            --tag "CLI pid $pid running ${et}s: $(tr '\0' ' ' < "/proc/$pid/cmdline" 2>/dev/null | cut -c1-200)" > /dev/null
    done
    if [ -n "$log" ] && [ -f "$log" ] && [ "$now" -ge "$quiet_until" ] && pgrep -f "$busy" > /dev/null 2>&1; then
        age=$((now - $(stat -c %Y "$log")))
        if [ "$age" -ge "$silent" ]; then
            dumps=$((dumps + 1))
            bash "$here/hang-dump.sh" --out "$out" "${dumpargs[@]}" --tag "web server log silent for ${age}s" > /dev/null
            # The same silence is dumped again only after twice its threshold more.
            quiet_until=$((now + 2 * silent))
        fi
    fi
    sleep "$interval"
done
