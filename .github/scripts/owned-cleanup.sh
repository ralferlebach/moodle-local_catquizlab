#!/bin/bash
# Clean up what this job started, and nothing else (#188 AK04): the processes whose ids the job wrote to its pid
# directory (one file per process, "<pid> <start time>", own-process.sh), each only while the same process — the same
# start time, the same user — still runs; then the job's own temporary directory.
#
# Evidence first, in this order:
#   1. the files and directories named in $OWNED_EVIDENCE (one path per line) are secured in $OWNED_EVIDENCE_DIR by
#      evidence-rescue.sh — file by file, with room checked, resumable;
#   2. when an owned process still runs (a step that hung or leaked a process) and $OWNED_HANG_DUMP is set, a process
#      and lock dump (hang-dump.sh, options from $OWNED_HANG_ARGS) is written there before it is stopped;
#   3. only then are the processes stopped (TERM, after 5 s KILL — the same process only) and the temporary directory
#      removed — but not while evidence is pending: then the directory is kept, said, and the exit status is 3.
# Another user's process, or a pid reused by another process, is never touched; nothing is looked up by name.
#
#   owned-cleanup.sh <pid dir> [<tmp dir>]
set -uo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
piddir="${1:?pid directory}"
tmpdir="${2:-}"
evidence="${OWNED_EVIDENCE_DIR:-}"

rescue=0
if [ -n "$evidence" ] && [ -n "${OWNED_EVIDENCE:-}" ] && [ -r "${OWNED_EVIDENCE}" ]; then
    bash "$here/evidence-rescue.sh" "${OWNED_EVIDENCE}" "$evidence"
    rescue=$?
fi

same() {  # same <pid> <start time>: the recorded process, still running, this user's
    [ -r "/proc/$1/stat" ] && [ "$(awk '{print $22}' "/proc/$1/stat" 2>/dev/null)" = "$2" ] \
        && [ "$(stat -c %u "/proc/$1" 2>/dev/null)" = "$(id -u)" ]
}

live=()
kept=0
if [ -d "$piddir" ]; then
    for f in "$piddir"/*.pid; do
        [ -e "$f" ] || continue
        read -r pid started < "$f" || true
        case "$pid" in ''|*[!0-9]*) rm -f -- "$f"; continue ;; esac
        if same "$pid" "$started"; then
            live+=("$pid:$started")
        elif [ -r "/proc/$pid/stat" ]; then
            kept=$((kept + 1))
        fi
        rm -f -- "$f"
    done
fi

if [ "${#live[@]}" -gt 0 ] && [ -n "${OWNED_HANG_DUMP:-}" ]; then
    # shellcheck disable=SC2086
    bash "$here/hang-dump.sh" --out "$OWNED_HANG_DUMP" ${OWNED_HANG_ARGS:-} \
        --tag "owned process(es) still running at cleanup: ${live[*]}"
fi

stopped=0
for entry in "${live[@]}"; do
    pid="${entry%%:*}"
    kill -TERM "$pid" 2>/dev/null && stopped=$((stopped + 1))
done
for _ in 1 2 3 4 5 6 7 8 9 10; do
    left=0
    for entry in "${live[@]}"; do same "${entry%%:*}" "${entry#*:}" && left=1; done
    [ "$left" -eq 0 ] && break
    sleep 0.5
done
for entry in "${live[@]}"; do
    same "${entry%%:*}" "${entry#*:}" && kill -KILL "${entry%%:*}" 2>/dev/null
done

if [ -n "$tmpdir" ] && [ -d "$tmpdir" ]; then
    if [ "$rescue" -eq 0 ]; then
        rm -rf -- "${tmpdir:?}"
    else
        echo "owned-cleanup: evidence pending (evidence-rescue exit $rescue): ${tmpdir} kept"
    fi
fi
echo "owned-cleanup: ${stopped} process(es) of this job stopped, ${kept} pid(s) now another process's left alone"
[ "$rescue" -eq 0 ] || exit 3
exit 0
