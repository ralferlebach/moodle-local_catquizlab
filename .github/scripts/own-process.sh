#!/bin/bash
# Record a process this job started, for owned-cleanup.sh (#188 AK04): its pid and start time in <pid dir>.
#
#   own-process.sh <pid dir> <pid>
set -euo pipefail
piddir="${1:?pid directory}"
pid="${2:?pid}"
mkdir -p "$piddir"
started=$(awk '{print $22}' "/proc/$pid/stat")
echo "$pid $started" > "$piddir/$pid.pid"
