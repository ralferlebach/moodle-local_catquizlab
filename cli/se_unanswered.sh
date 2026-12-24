#!/bin/bash
# The unanswered case of the SE regression (#197 DoD02) against a real installation: the paired fixture with one fixed
# twin (2PL, a root with two subscales, the same pool and answers), CLASSIC and CAT, pilots set before any worker. Real
# workers play both; the engine's own clean-up closes the CLASSIC sitting by the time limit with its next question on the
# page — presented, not answered. Then cli/se_check.php: engine, trace, results, CSV and package alike, the Fisher
# reference over the answered productive items only, for the root and every local scale.
#
#   MOODLE_ROOT=<dir with local/catquizlab> CORE_ROOT=<dir with admin/cli> bash cli/se_unanswered.sh
#
# Exit 0 only when every collected sitting matches and one had a presented question left unanswered.
set -u
PLUGINROOT="${MOODLE_ROOT:-/home/claude/moodle}"
CORE="${CORE_ROOT:-$PLUGINROOT}"
CLI="$PLUGINROOT/local/catquizlab/cli"
OUT="${OUT:-/tmp/catquizlab-se-unanswered}"
mkdir -p "$OUT"
cd "$CORE" || exit 2
# Each first execution ends after nine answers; its retry continues the engine attempt (at once: no spread).
export CATQUIZLAB_FAULTS="${CATQUIZLAB_FAULTS:-endexecution@10}"
spread=$(php admin/cli/cfg.php --component=local_catquizlab --name=retry_spread 2>/dev/null)
php admin/cli/cfg.php --component=local_catquizlab --name=retry_spread --set=0
restore() {
    if [ -n "$spread" ]; then
        php admin/cli/cfg.php --component=local_catquizlab --name=retry_spread --set="$spread"
    else
        php admin/cli/cfg.php --component=local_catquizlab --name=retry_spread --unset
    fi
}
trap restore EXIT

php "$CLI/se_paired.php" --define --name="SE regression: unanswered" --persons=1 --strategies=classic,fastest \
    | tee "$OUT/define.log"
E=$(sed -n 's/^Defined experiment \([0-9]*\)\..*/\1/p' "$OUT/define.log")
[ -n "$E" ] || { echo "No experiment defined." >&2; exit 1; }
php admin/cli/scheduled_task.php --execute='\local_catquizlab\task\pipeline_tick' > "$OUT/tick0.log" 2>&1
php admin/cli/adhoc_task.php --execute --classname='\local_catquizlab\task\prepare_experiment' > "$OUT/prepare.log" 2>&1
php admin/cli/adhoc_task.php --execute --classname='\local_catquizlab\task\orchestrate_run' > "$OUT/orchestrate.log" 2>&1
php "$CLI/se_paired.php" --pilots=4 --experimentid="$E" | tee "$OUT/pilots.log"
[ "${PIPESTATUS[0]}" = 0 ] || exit 1
php "$CLI/timeout_recovery_check.php" --experimentid="$E" --minutes="${MINUTES:-15}" --no-recovery | tee "$OUT/timeout.txt"
[ "${PIPESTATUS[0]}" = 0 ] || exit 1
php "$CLI/se_check.php" --experimentid="$E" --expect-unanswered ${RSCRIPT:+--rscript="$RSCRIPT"} | tee "$OUT/se-check.txt"
status=${PIPESTATUS[0]}
php "$CLI/se_check.php" --experimentid="$E" --json > "$OUT/se-check.json"
exit "$status"
