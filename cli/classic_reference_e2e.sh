#!/usr/bin/env bash
# #198 DoD03 with real workers (worker-e2e.yml): three campaigns of one design played through the execution line by
# the real workers — CLASSIC once, in Short — then Short assigned as the CLASSIC reference of Middle and Long and
# checked against pages, pair list, research package and, with RSCRIPT, the R re-analysis (cli/classic_reference_e2e.php).
# Environment: MOODLE_ROOT (the plugin's Moodle root), CORE_ROOT (where admin/cli is; the same below Moodle 5.1),
# OUT (evidence), RSCRIPT (optional).
set -u
PLUGINROOT="${MOODLE_ROOT:-/home/claude/moodle}"
CORE="${CORE_ROOT:-$PLUGINROOT}"
CLI="$PLUGINROOT/local/catquizlab/cli"
OUT="${OUT:-/tmp/catquizlab-classicref}"
mkdir -p "$OUT"
cd "$CORE" || exit 2

php "$CLI/classic_reference_e2e.php" --define | tee "$OUT/define.log"
line="$(sed -n 's/^Defined experiments short=\([0-9]*\) middle=\([0-9]*\) long=\([0-9]*\) sittings=\([0-9]*\)\..*/\1 \2 \3 \4/p' "$OUT/define.log")"
read -r S M L N <<< "$line"
if [ -z "${S:-}" ] || [ -z "${M:-}" ] || [ -z "${L:-}" ] || [ -z "${N:-}" ]; then
    echo "No experiments defined." >&2
    exit 1
fi
for i in $(seq 1 90); do
    php admin/cli/scheduled_task.php --execute='\local_catquizlab\task\pipeline_tick' > /dev/null 2>&1
    php admin/cli/adhoc_task.php --execute > /dev/null 2>&1
    # Open: queued, running, trace pending; all: every sitting of the three, once prepared.
    # shellcheck disable=SC2016 # PHP code, expanded by PHP.
    read -r left all < <(php -r 'define("CLI_SCRIPT", 1); require $argv[1] . "/config.php"; $in = "SELECT COUNT(a.id) FROM {local_catquizlab_attempt} a JOIN {local_catquizlab_run} r ON r.id = a.runid WHERE r.experimentid IN (?, ?, ?)"; $e = [(int) $argv[2], (int) $argv[3], (int) $argv[4]]; echo $DB->count_records_sql($in . " AND a.status IN (0, 10, 25)", $e), " ", $DB->count_records_sql($in, $e);' "$CORE" "$S" "$M" "$L")
    workers=$(pgrep -fc "run_attempt.js" || true)
    echo "round $i: sittings $all of $N prepared, $left open, workers $workers"
    if [ "$all" = "$N" ] && [ "$left" = 0 ] && [ "$workers" = 0 ]; then
        break
    fi
    sleep 10
done
php "$CLI/classic_reference_e2e.php" --check --short="$S" --middle="$M" --long="$L" --out="$OUT" \
    ${RSCRIPT:+--rscript="$RSCRIPT"} | tee "$OUT/check.txt"
status=${PIPESTATUS[0]}
# #197 beside it: the SE of the same real sittings everywhere they are shown, for the source and both targets.
for e in "$S" "$M" "$L"; do
    php "$CLI/se_check.php" --experimentid="$e" | tee "$OUT/se-check-$e.txt"
    [ "${PIPESTATUS[0]}" = 0 ] || status=1
done
exit "$status"
