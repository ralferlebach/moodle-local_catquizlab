#!/bin/bash
# The SE regression of #197 DoD02 against a real installation: the paired fixture (cli/se_paired.php), prepared by the
# line, pilots set before any worker, played by real workers through the pipeline, then cli/se_check.php — the engine's
# θ and SE against trace, results, CSV and research package, and the Fisher reference over the productive root items.
#
#   MOODLE_ROOT=<dir with local/catquizlab> CORE_ROOT=<dir with admin/cli> bash cli/se_paired.sh
#
# Exit 0 only when every collected sitting matches and the pilots were played as pilots.
set -u
PLUGINROOT="${MOODLE_ROOT:-/home/claude/moodle}"
CORE="${CORE_ROOT:-$PLUGINROOT}"
CLI="$PLUGINROOT/local/catquizlab/cli"
OUT="${OUT:-/tmp/catquizlab-se}"
mkdir -p "$OUT"
cd "$CORE" || exit 2

php "$CLI/se_paired.php" --define | tee "$OUT/define.log"
E=$(sed -n 's/^Defined experiment \([0-9]*\)\..*/\1/p' "$OUT/define.log")
[ -n "$E" ] || { echo "No experiment defined." >&2; exit 1; }
# The line's own steps, without a worker: the queue starts the experiment, preparation creates the runs, orchestration
# sets them up. Then the pilots, then the workers.
php admin/cli/scheduled_task.php --execute='\local_catquizlab\task\pipeline_tick' > "$OUT/tick0.log" 2>&1
php admin/cli/adhoc_task.php --execute --classname='\local_catquizlab\task\prepare_experiment' > "$OUT/prepare.log" 2>&1
php admin/cli/adhoc_task.php --execute --classname='\local_catquizlab\task\orchestrate_run' > "$OUT/orchestrate.log" 2>&1
php "$CLI/se_paired.php" --pilots=4 --experimentid="$E" | tee "$OUT/pilots.log" || exit 1
left=1
for i in $(seq 1 60); do
    php admin/cli/adhoc_task.php --execute > /dev/null 2>&1
    php admin/cli/scheduled_task.php --execute='\local_catquizlab\task\pipeline_tick' > /dev/null 2>&1
    # shellcheck disable=SC2016 # PHP code, expanded by PHP.
    left=$(php -r 'define("CLI_SCRIPT", 1); require $argv[1] . "/config.php"; echo $DB->count_records_select("local_catquizlab_attempt", "status IN (0, 10) AND runid IN (SELECT id FROM {local_catquizlab_run} WHERE experimentid = ?)", [(int) $argv[2]]);' "$CORE" "$E")
    workers=$(pgrep -fc "run_attempt.js" || true)
    echo "round $i: sittings left $left, workers $workers"
    [ "$left" = 0 ] && [ "$workers" = 0 ] && break
    sleep 10
done
php "$CLI/se_check.php" --experimentid="$E" ${RSCRIPT:+--rscript="$RSCRIPT"} | tee "$OUT/se-check.txt"
status=${PIPESTATUS[0]}
# The pilots must have been played as pilots: a regression that never meets one proves nothing about them.
awk '{ for (f = 1; f <= NF; f++) if ($f ~ /^[0-9]+\/[0-9]+\/[0-9]+\/[0-9]+$/) { split($f, c, "/"); if (c[3] > 0) found = 1 } }
     END { exit found ? 0 : 1 }' "$OUT/se-check.txt" \
    || { echo "No pilot question was played as a pilot." >&2; status=1; }
exit "$status"
