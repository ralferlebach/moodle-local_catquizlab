#!/usr/bin/env bash
# D1: one segment of a cell that does not fit one job — 2500 answers at 20 or 30 workers (d1_cells.py) — played as the
# long run of #172 plays its segments: segment 1 defines the sittings, every segment plays until its time is up and
# stops the experiment as "Stop experiment" does; the next segment restores the database and data directory and
# resumes (cli/long_run_segment.php). The checkpoint between the segments is #172's (long_run_checkpoint.py): checked
# before anything is restored, handed on only by a green segment.
#
# Per segment the same telemetry as a step of load_matrix.sh, under the step name segN: the requests (request_report,
# raw), the engine's traces and spans, the samples (load_sampler), the database (db_health, d1-db.sh statement
# statistics), a matrix.jsonl row. The segment in which the last sitting ends checks the run (long_run_check.php, as
# check.json and check.txt) and keeps its lifecycle. Anything missing ends the segment red (set -e, d1_telemetry_check.py).
#
# Environment: DB (pgsql|mariadb), ANSWERS, WORKERS, SEG (1..4), LINE (the cell's checkpoint line), STATE (the state
# directory: downloaded from the segment before, uploaded by this one once its checkpoint is written), OUT (evidence),
# MOODLE_ROOT, CORE_ROOT, SCRIPTS (.github/scripts; test_d1_segment_contract.py plays this script offline against stand-ins
# of Moodle and the database, with INITD for the services' directory), SEGMENT_MIN (most minutes of play, from the plan; default 250
# as d1_cells.py), STEP_DEADLINE
# (epoch seconds the step is stopped at, default now + 330 minutes), POST_MIN (minutes kept after play for the
# checkpoint and the reports, default 45), WEBLIMIT.
# EFFECTIVE (the cell's effective answers from the plan, d1_cells.py: a classical sitting answers its whole pool, 2502
# for ANSWERS 2500) — required: segment 1 refuses a prepared pool of another size before anything is played and writes
# $OUT/design.json; the segment that finishes checks the traces against EFFECTIVE (re-audit 2026121800 5.3: D1
# 50507193371 checked complete traces of 2502 answers against the nominal 2500 and called them failed).
# Writes "done=true|false" and "checkpoint=written|none" to $GITHUB_OUTPUT.
#
# Re-audits 2026121701/02 (#172/#177/#183): all eight segment-1 jobs of D1 49918437499 were red in "Play segment 1"
# and the follow-up jobs found no checkpoint. The cause, read by the auditor in the original job logs: the matrix row,
# built inline here, iterated the summary's sittings maps "before"/"after" as lists — they are objects keyed by sitting
# id — and stopped with "AttributeError: 'str' object has no attribute 'get'" after 23 000–34 000 answers each; not
# the time limit (build 2026121701 assumed that, wrongly). The row and the hand-on state are read by
# d1_segment_row.py now, with the producer's counters checked against the maps and a self-test on the real format.
# Kept from 2026121701: the play ends at the step's deadline less POST_MIN, and the checkpoint is written before the
# reports, so a report that fails still makes the segment red but its fresh state is handed on. The times of the
# phases are written to $OUT/$name-phases.jsonl: the measured budget of the checkpoint and the reports.
set -euo pipefail
: "${DB:?}" "${ANSWERS:?}" "${EFFECTIVE:?}" "${WORKERS:?}" "${SEG:?}" "${LINE:?}" "${STATE:?}" "${OUT:?}" "${MOODLE_ROOT:?}" "${CORE_ROOT:?}" "${SCRIPTS:?}"
SEGMENT_MIN="${SEGMENT_MIN:-250}"
STEP_DEADLINE="${STEP_DEADLINE:-$(( $(date +%s) + 330 * 60 ))}"
POST_MIN="${POST_MIN:-45}"
CLI="$MOODLE_ROOT/local/catquizlab/cli"
name="seg$SEG"
mkdir -p "$OUT" "$STATE"
output() { if [ -n "${GITHUB_OUTPUT:-}" ]; then echo "$1" >> "$GITHUB_OUTPUT"; fi; }
stopworkers() { for p in $(pgrep -f 'worker/run_attempt.js' || true); do kill "$p" || true; done; sleep 5; }
phase() { echo "{\"phase\": \"$1\", \"at\": $(date +%s)}" >> "$OUT/$name-phases.jsonl"; }
phase start

cd "$MOODLE_ROOT"
resume=""
if [ "$SEG" -gt 1 ]; then
    verdict="$(python3 "$SCRIPTS/long_run_checkpoint.py" verify --state "$STATE" --segment "$SEG" --line "$LINE")"
    echo "$verdict"
    todo="$(sed -n 's/^todo=//p' <<< "$verdict")"
    experiment="$(sed -n 's/^experiment=//p' <<< "$verdict")"
    if [ "$todo" != true ]; then
        cp "$STATE/done.json" "$OUT/finished-earlier.json"
        echo "The cell ended in an earlier segment: nothing to play."
        output "done=true"
        exit 0
    fi
    # As acceptance.yml restores a segment of #172: the web server stopped, the database and the data directory back,
    # planner statistics gathered (d1-db.sh restore), the web server started, the caches purged.
    fpm="$(find "${INITD:-/etc/init.d}" -maxdepth 1 -name 'php*-fpm' -printf '%f\n' | head -n 1)"
    test -n "$fpm"
    sudo service apache2 stop
    sudo service "$fpm" stop
    bash "$SCRIPTS/d1-db.sh" "$DB" restore "$STATE/moodle.dump"
    sudo find "$HOME/moodledata" -mindepth 1 -maxdepth 1 -exec rm -rf {} +
    sudo tar -xzf "$STATE/moodledata.tgz" -C "$HOME/moodledata"
    sudo chown -R "$(stat -c %U "$HOME/moodledata")" "$HOME/moodledata"
    sudo chmod -R a+rwX "$HOME/moodledata"
    sudo service "$fpm" start
    sudo service apache2 start
    (cd "${CORE_ROOT:?}" && php admin/cli/purge_caches.php)
    python3 "$SCRIPTS/long_run_checkpoint.py" consume --state "$STATE"
    resume="--resume"
else
    stopworkers
    # Classical sittings play their whole pool, which smoke.php sizes at twice the answer floor (load_matrix.sh).
    php "$CLI/smoke.php" --strategy=classic --persons="$WORKERS" --concurrency="$WORKERS" \
        --minanswers=$(( ANSWERS / 2 )) --prepare-only --keep --summary="$OUT/prepared.json" | tee "$OUT/prepared.txt"
    experiment="$(python3 -c 'import json,sys; print(int(json.load(open(sys.argv[1]))["experimentid"]))' "$OUT/prepared.json")"
    # The pool as prepared against the effective count the plan manifested: another size is a different design, and
    # nothing is played (5.3). The design is written before the play, beside the evidence.
    python3 - "$OUT/prepared.json" "$ANSWERS" "$EFFECTIVE" "$OUT/design.json" <<'PY'
import json, sys
prepared, nominal, effective, out = sys.argv[1], int(sys.argv[2]), int(sys.argv[3]), sys.argv[4]
pool = json.load(open(prepared)).get('poolitems')
if not isinstance(pool, int) or pool != effective:
    print(f'::error::the prepared pool holds {pool} items, the plan manifests {effective} effective answers for '
          f'{nominal} nominal: a different design, nothing played', file=sys.stderr)
    sys.exit(1)
json.dump({'nominal': nominal, 'effective': effective, 'poolitems': pool}, open(out, 'w'))
print(f'Design: {nominal} nominal answers, {effective} effective (the prepared pool).')
PY
fi
test "${experiment:-0}" -gt 0
output "checkpoint=none"
phase prepared

# The minutes of play: what the step has left, less the time kept for the checkpoint and the reports.
left=$(( (STEP_DEADLINE - $(date +%s)) / 60 - POST_MIN ))
playmin=$(( left < SEGMENT_MIN ? left : SEGMENT_MIN ))
echo "Play $playmin minutes (the step has $(( left + POST_MIN )) left, $POST_MIN kept for the checkpoint and the reports)."
if [ "$playmin" -lt 20 ]; then
    echo "::error::only $playmin minutes left to play after the preparation: nothing played, nothing measured" >&2
    exit 1
fi

# A report's output to its file, its errors beside it (FILE.err): a report that fails shows why in the log and ends
# the segment red. Run 134224899386 lost segment 1 to a db_health.php fatal that went into the evidence file unseen.
report() {
    local file="$1" rc=0
    shift
    php "$@" > "$file" 2> "$file.err" || rc=$?
    if [ "$rc" -ne 0 ]; then
        echo "::error::$(basename "$1") exit $rc (output $(basename "$file"))"
        tail -n 20 "$file.err" "$file" >&2 || true
        return "$rc"
    fi
}

bash "$SCRIPTS/d1-db.sh" "$DB" begin "$name" "$OUT"
php "$CLI/db_health.php" --snapshot > "$OUT/$name-db-before.json"
from=$(date +%s)
php "$CLI/load_sampler.php" --seconds=$(( SEGMENT_MIN * 60 + 900 )) ${STATUS_URL:+--status-url="$STATUS_URL"} \
    > "$OUT/$name-samples.jsonl" &
sampler=$!
rc=0
php "$CLI/long_run_segment.php" --experimentid="$experiment" --minutes="$playmin" --concurrency="$WORKERS" \
    ${resume:+"$resume"} --summary="$OUT/segment-$SEG.json" > "$OUT/$name.log" 2>&1 || rc=$?
until=$(date +%s)
stopworkers
kill "$sampler" 2>/dev/null || true
wait "$sampler" 2>/dev/null || true
bash "$SCRIPTS/d1-db.sh" "$DB" end "$name" "$OUT"

# The checkpoint first: played without a problem and not finished, the state for the next segment — before any report.
phase played
played="$(python3 "$SCRIPTS/d1_segment_row.py" state "$OUT/segment-$SEG.json" "$rc")"
if [ "$played" = open ]; then
    bash "$SCRIPTS/d1-db.sh" "$DB" dump "$STATE/moodle.dump"
    sudo tar -czf "$STATE/moodledata.tgz" -C "$HOME/moodledata" --exclude=./cache --exclude=./localcache \
        --exclude=./sessions --exclude=./temp .
    sudo chown "$(id -u)" "$STATE/moodledata.tgz"
    python3 "$SCRIPTS/long_run_checkpoint.py" write --state "$STATE" --segment "$SEG" --line "$LINE" \
        --summary "$OUT/segment-$SEG.json"
    output "checkpoint=written"
    phase checkpoint
fi
report "$OUT/$name-db.json" "$CLI/db_health.php" --before="$OUT/$name-db-before.json" --from="$from" --until="$until"
report "$OUT/$name-requests.json" "$CLI/request_report.php" --from="$from" --until="$until" --json \
    --raw="$OUT/$name-requests.csv"
report "$OUT/$name-traces.json" "$CLI/trace_report.php" --from="$from" --until="$until" --json \
    --spans-ndjson="$OUT/$name-spans.ndjson"
phase reported
# The row of the matrix (d1_segment_row.py, re-audit 2026121702: the summary's sittings maps are objects).
done="$(python3 "$SCRIPTS/d1_segment_row.py" row "$OUT/segment-$SEG.json" "$OUT/matrix.jsonl" "$name" "$WORKERS" \
    "$from" "$until" "$rc" "$OUT/$name-samples.jsonl" "$OUT/$name-requests.json" "$OUT/$name-traces.json" \
    "${WEBLIMIT:-}")"
python3 "$SCRIPTS/d1_telemetry_check.py" "$OUT" "$name" | tee "$OUT/$name-telemetry.txt"
if [ "$done" = true ]; then
    # The end's proofs, structured (re-audit 2026122200 3.2: a text marker is no proof): the lifecycle first, so that
    # it is kept also when the check fails; the check as JSON (check.json, read by d1_compare.py), then as text.
    php "$CLI/export_lifecycle.php" --experimentid="$experiment" > "$OUT/lifecycle.ndjson"
    checkrc=0
    php "$CLI/long_run_check.php" --experimentid="$experiment" --answers="$EFFECTIVE" --json > "$OUT/check.json" \
        || checkrc=$?
    php "$CLI/long_run_check.php" --experimentid="$experiment" --answers="$EFFECTIVE" | tee "$OUT/check.txt"
    if [ "$checkrc" -ne 0 ]; then
        echo "::error::the long run check (JSON) exit $checkrc" >&2
        exit 1
    fi
    python3 "$SCRIPTS/long_run_checkpoint.py" finish --state "$STATE" --segment "$SEG" --line "$LINE" \
        --summary "$OUT/segment-$SEG.json"
elif [ "$played" != open ]; then
    # A segment with a problem is red: no state is handed on, nothing older is played again.
    echo "::error::segment $SEG ended with a problem (segment-$SEG.json): no checkpoint" >&2
    exit 1
fi
output "done=$done"
phase end
if [ "$done" != true ] && [ "$SEG" -ge "${SEG_MAX:-4}" ]; then
    echo "The cell did not finish in ${SEG_MAX:-4} segments: no measurement of it." >&2
    exit 1
fi
