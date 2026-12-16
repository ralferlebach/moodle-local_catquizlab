#!/usr/bin/env bash
# D1: one segment of a cell that does not fit one job — 2500 answers at 20 or 30 workers (d1_cells.py) — played as the
# long run of #172 plays its segments: segment 1 defines the sittings, every segment plays until its time is up and
# stops the experiment as "Stop experiment" does; the next segment restores the database and data directory and
# resumes (cli/long_run_segment.php). The checkpoint between the segments is #172's (long_run_checkpoint.py): checked
# before anything is restored, handed on only by a green segment.
#
# Per segment the same telemetry as a step of load_matrix.sh, under the step name segN: the requests (request_report,
# raw), the engine's traces and spans, the samples (load_sampler), the database (db_health, d1-db.sh statement
# statistics), a matrix.jsonl row. The segment in which the last sitting ends checks the run (long_run_check.php) and
# keeps its lifecycle. Anything missing ends the segment red (set -e, d1_telemetry_check.py).
#
# Environment: DB (pgsql|mariadb), ANSWERS, WORKERS, SEG (1..4), LINE (the cell's checkpoint line), STATE (the state
# directory: downloaded from the segment before, uploaded by this one when green), OUT (evidence), MOODLE_ROOT,
# CORE_ROOT, SCRIPTS (.github/scripts), SEGMENT_MIN (minutes of play, default 290), WEBLIMIT.
# Writes "done=true|false" to $GITHUB_OUTPUT.
set -euo pipefail
: "${DB:?}" "${ANSWERS:?}" "${WORKERS:?}" "${SEG:?}" "${LINE:?}" "${STATE:?}" "${OUT:?}" "${MOODLE_ROOT:?}" "${CORE_ROOT:?}" "${SCRIPTS:?}"
SEGMENT_MIN="${SEGMENT_MIN:-290}"
CLI="$MOODLE_ROOT/local/catquizlab/cli"
name="seg$SEG"
mkdir -p "$OUT" "$STATE"
output() { if [ -n "${GITHUB_OUTPUT:-}" ]; then echo "$1" >> "$GITHUB_OUTPUT"; fi; }
stopworkers() { for p in $(pgrep -f 'worker/run_attempt.js' || true); do kill "$p" || true; done; sleep 5; }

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
    fpm="$(find /etc/init.d -maxdepth 1 -name 'php*-fpm' -printf '%f\n' | head -n 1)"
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
fi
test "${experiment:-0}" -gt 0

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
php "$CLI/long_run_segment.php" --experimentid="$experiment" --minutes="$SEGMENT_MIN" --concurrency="$WORKERS" \
    ${resume:+"$resume"} --summary="$OUT/segment-$SEG.json" > "$OUT/$name.log" 2>&1 || rc=$?
until=$(date +%s)
stopworkers
kill "$sampler" 2>/dev/null || true
wait "$sampler" 2>/dev/null || true
bash "$SCRIPTS/d1-db.sh" "$DB" end "$name" "$OUT"
report "$OUT/$name-db.json" "$CLI/db_health.php" --before="$OUT/$name-db-before.json" --from="$from" --until="$until"
report "$OUT/$name-requests.json" "$CLI/request_report.php" --from="$from" --until="$until" --json \
    --raw="$OUT/$name-requests.csv"
report "$OUT/$name-traces.json" "$CLI/trace_report.php" --from="$from" --until="$until" --json \
    --spans-ndjson="$OUT/$name-spans.ndjson"
done="$(python3 - "$OUT/segment-$SEG.json" "$OUT/matrix.jsonl" "$name" "$WORKERS" "$from" "$until" "$rc" \
    "$OUT/$name-samples.jsonl" "$OUT/$name-requests.json" "$OUT/$name-traces.json" "${WEBLIMIT:-}" <<'PY'
import json, sys
summaryf, matrix, name, workers, start, end, rc, samplesf, reqf, tracesf, weblimit = sys.argv[1:12]
try:
    s = json.load(open(summaryf))
except (OSError, ValueError):
    s = {'problems': ['no segment summary'], 'done': False}
samples = 0
for line in open(samplesf):
    try:
        json.loads(line)
        samples += 1
    except ValueError:
        pass
r = json.load(open(reqf))
t = json.load(open(tracesf))
problems = list(s.get('problems') or [])
if int(rc) != 0 and not problems:
    problems.append(f'long_run_segment.php exit {rc}')
row = {'step': name, 'mode': 'classic', 'workers': int(workers), 'persons': int(workers), 'kind': 'segment',
       'result': 'FAIL' if problems else 'PASS', 'verdict_reasons': problems, 'seconds': int(end) - int(start),
       'from': int(start), 'until': int(end), 'samples': samples, 'requests': r.get('requests'),
       'http5xx': r.get('http5xx'), 'fatals': r.get('fatals'), 'php_peak_mb': r.get('peakmb'),
       'queries_per_request': r.get('queries'), 'request_ms': r.get('durationms'), 'web_memory_limit': weblimit,
       'engine_traces': t.get('traces'), 'engine_kinds': t.get('kinds'), 'engine_selector_ms': t.get('selector'),
       'answered_before': sum(int(x.get('answered') or 0) for x in (s.get('before') or [])),
       'answered_after': sum(int(x.get('answered') or 0) for x in (s.get('after') or [])), 'done': bool(s.get('done'))}
with open(matrix, 'a') as f:
    f.write(json.dumps(row) + '\n')
print('true' if s.get('done') and not problems else 'false')
PY
)"
python3 "$SCRIPTS/d1_telemetry_check.py" "$OUT" "$name" | tee "$OUT/$name-telemetry.txt"
if [ "$done" = true ]; then
    php "$CLI/long_run_check.php" --experimentid="$experiment" --answers="$ANSWERS" | tee "$OUT/check.txt"
    php "$CLI/export_lifecycle.php" --experimentid="$experiment" > "$OUT/lifecycle.ndjson"
    python3 "$SCRIPTS/long_run_checkpoint.py" finish --state "$STATE" --segment "$SEG" --line "$LINE" \
        --summary "$OUT/segment-$SEG.json"
else
    # Played without a problem and not finished: the state for the next segment. A segment with a problem is red here.
    python3 -c 'import json,sys; s=json.load(open(sys.argv[1])); sys.exit(1 if s.get("problems") else 0)' "$OUT/segment-$SEG.json"
    bash "$SCRIPTS/d1-db.sh" "$DB" dump "$STATE/moodle.dump"
    sudo tar -czf "$STATE/moodledata.tgz" -C "$HOME/moodledata" --exclude=./cache --exclude=./localcache \
        --exclude=./sessions --exclude=./temp .
    sudo chown "$(id -u)" "$STATE/moodledata.tgz"
    python3 "$SCRIPTS/long_run_checkpoint.py" write --state "$STATE" --segment "$SEG" --line "$LINE" \
        --summary "$OUT/segment-$SEG.json"
fi
output "done=$done"
if [ "$done" != true ] && [ "$SEG" -ge "${SEG_MAX:-4}" ]; then
    echo "The cell did not finish in ${SEG_MAX:-4} segments: no measurement of it." >&2
    exit 1
fi
