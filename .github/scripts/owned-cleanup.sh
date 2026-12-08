#!/bin/bash
# Clean up what this job started, and nothing else (#188 AK04): the processes whose ids the job wrote to its pid
# directory (one file per process, "<pid> <start time>"), each only while the same process — the same start time — still
# runs; then the job's own temporary directory. Evidence first: the logs named in $OWNED_EVIDENCE (one path per line)
# are copied to $OWNED_EVIDENCE_DIR before anything is stopped or removed. Another user's process, or a pid reused by
# another process, is never touched.
#
#   owned-cleanup.sh <pid dir> [<tmp dir>]
set -uo pipefail
piddir="${1:?pid directory}"
tmpdir="${2:-}"
evidence="${OWNED_EVIDENCE_DIR:-}"

if [ -n "$evidence" ] && [ -n "${OWNED_EVIDENCE:-}" ] && [ -r "${OWNED_EVIDENCE}" ]; then
    mkdir -p "$evidence"
    while IFS= read -r path; do
        [ -n "$path" ] && [ -e "$path" ] && cp -a -- "$path" "$evidence/" 2>/dev/null
    done < "${OWNED_EVIDENCE}"
fi

stopped=0
kept=0
if [ -d "$piddir" ]; then
    for f in "$piddir"/*.pid; do
        [ -e "$f" ] || continue
        read -r pid started < "$f" || true
        case "$pid" in ''|*[!0-9]*) rm -f -- "$f"; continue ;; esac
        if [ -r "/proc/$pid/stat" ]; then
            now=$(awk '{print $22}' "/proc/$pid/stat" 2>/dev/null)
            owner=$(stat -c %u "/proc/$pid" 2>/dev/null)
            if [ "$now" = "$started" ] && [ "$owner" = "$(id -u)" ]; then
                kill -TERM "$pid" 2>/dev/null && stopped=$((stopped + 1))
            else
                kept=$((kept + 1))
            fi
        fi
        rm -f -- "$f"
    done
fi
if [ -n "$tmpdir" ] && [ -d "$tmpdir" ]; then
    rm -rf -- "${tmpdir:?}"
fi
echo "owned-cleanup: ${stopped} process(es) of this job stopped, ${kept} pid(s) now another process's left alone"
