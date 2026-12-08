#!/bin/bash
# This file is part of Moodle - https://moodle.org/
#
# Moodle is free software: you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by
# the Free Software Foundation, either version 3 of the License, or
# (at your option) any later version.
#
# Moodle is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with Moodle.  If not, see <https://www.gnu.org/licenses/>.
#
# Real load comparison of the forecast after Experiment 27 (#181 DoD06): six strategies in one experiment, a long
# CLASSIC tail, 100 planned workers, effective slots varied while it runs, the engine's population guard at half the
# largest slot count, late retries of the long sittings (their first execution ends after 29 answers and the retry goes
# on with the answers kept). Every 5 s a forecast and poll snapshot (smoke.php --eta-probe/--watch-page); the slot
# changes are logged with their time. At the end eta_load_compare.py sets every forecast against the actual end of its
# run and of the experiment, by slot phase, and checks the units (worker time over slots against calendar time).
#
#     MOODLE_ROOT=/var/www/moodle CORE_ROOT=/var/www/moodle OUT=/tmp/eta-compare \
#         PLANNED=100 CAPS="0:6 600:3 1200:6" GUARD=3 PERSONS=40 POOL=300 \
#         local/catquizlab/cli/eta_load_compare.sh
#
# PLANNED is worker_concurrency (the planned workers), CAPS the effective slots as "seconds-from-start:slots" (set as
# worker_safety_cap), GUARD the engine's population minimum (local_catquiz population_minimum), PERSONS the twins per
# strategy, POOL the items (a CLASSIC sitting answers the whole pool: the tail), MINUTES the time limit. Every setting
# it changes is put back on exit. Only for a test site: it plays real sittings with injected execution ends.
set -u
MOODLE_ROOT=${MOODLE_ROOT:?set MOODLE_ROOT (the directory with config.php)}
CORE_ROOT=${CORE_ROOT:-$MOODLE_ROOT}
OUT=${OUT:-/tmp/eta-compare}
PLANNED=${PLANNED:-100}
CAPS=${CAPS:-0:6 600:3 1200:6}
GUARD=${GUARD:-3}
PERSONS=${PERSONS:-40}
POOL=${POOL:-300}
MINUTES=${MINUTES:-100}
STRATEGIES=${STRATEGIES:-classic,fastest,allsubs,lowestsub,highestsub,relsubs}
HERE=$(cd "$(dirname "$0")" && pwd)

cfg() { php "$CORE_ROOT/admin/cli/cfg.php" "$@"; }
mkdir -p "$OUT"

# The web server the workers talk to must answer before anything is changed or played (#188 AK04): on 08.12.2026 a
# run started on a container whose web server was gone, and its workers ended at once (no-handshake).
WWWROOT=$(cd "$MOODLE_ROOT" && php -r 'define("CLI_SCRIPT", true); require "config.php"; echo $CFG->wwwroot;' 2>/dev/null)
if [ -z "$WWWROOT" ] || ! curl -fsS -L --max-time 10 -o /dev/null "$WWWROOT/login/index.php" 2>/dev/null; then
    echo "eta_load_compare: the web server does not answer at ${WWWROOT:-?}/login/index.php - not started" >&2
    exit 3
fi
rm -f -- "$OUT"/eta-probe.jsonl* "$OUT"/watch-page.jsonl* "$OUT"/caps.log "$OUT"/smoke.log "$OUT"/smoke-summary.json \
    "$OUT"/report.*

# The settings as they were, put back however this ends.
declare -A BEFORE
for key in local_catquizlab:worker_concurrency local_catquizlab:worker_safety_cap \
        local_catquizlab:loadguard_minfailures local_catquiz:population_minimum; do
    BEFORE[$key]=$(cfg --component="${key%%:*}" --name="${key##*:}" 2>/dev/null || true)
done
restore() {
    [ -n "${CAPPID:-}" ] && kill "$CAPPID" 2>/dev/null
    for key in "${!BEFORE[@]}"; do
        if [ -n "${BEFORE[$key]}" ]; then
            cfg --component="${key%%:*}" --name="${key##*:}" --set="${BEFORE[$key]}"
        else
            cfg --component="${key%%:*}" --name="${key##*:}" --unset
        fi
    done
}
trap restore EXIT

# The guard of Experiment 27 at half the largest slot count; the load guard off, so that the slots change only as
# CAPS says (the injected ends would count as capacity failures and halve them at a moment nobody chose).
cfg --component=local_catquiz --name=population_minimum --set="$GUARD"
cfg --component=local_catquizlab --name=loadguard_minfailures --set=0
first=${CAPS%% *}
cfg --component=local_catquizlab --name=worker_safety_cap --set="${first##*:}"
start=$(date +%s)
echo "$start ${first##*:} start" > "$OUT/caps.log"

# The slot changes, at their times from the start.
(
    for step in ${CAPS#* }; do
        [ "$step" = "$first" ] && continue
        at=$((start + ${step%%:*}))
        while [ "$(date +%s)" -lt "$at" ]; do sleep 2; done
        cfg --component=local_catquizlab --name=worker_safety_cap --set="${step##*:}"
        echo "$(date +%s) ${step##*:} change" >> "$OUT/caps.log"
    done
) &
CAPPID=$!

cd "$MOODLE_ROOT" || exit 2
CATQUIZLAB_FAULTS=endexecution@30 php local/catquizlab/cli/smoke.php --strategies="$STRATEGIES" --persons="$PERSONS" \
    --pool="$POOL" --minanswers=15 --concurrency="$PLANNED" --minutes="$MINUTES" \
    --eta-probe="$OUT/eta-probe.jsonl" --watch-page="$OUT/watch-page.jsonl" --summary="$OUT/smoke-summary.json" \
    > "$OUT/smoke.log" 2>&1
rc=$?
echo "$(date +%s) - end smoke rc=$rc" >> "$OUT/caps.log"
kill "$CAPPID" 2>/dev/null
CAPPID=

python3 "$HERE/eta_load_compare.py" "$OUT" "$PLANNED" "$GUARD"
prc=$?
[ "$rc" = 0 ] && [ "$prc" = 0 ]
