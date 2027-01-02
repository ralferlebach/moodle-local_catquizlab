#!/usr/bin/env bash
# The commands of moodle-ci.yml's job gate-selftest, in one place: the workflow calls one section per step, the local
# gate (tools/qs.sh) calls them all. One contract for both (re-audit 2026122200, section 3.1: the CI called
# `d1_cells.py plan --cells missing` without the --expect the plan has required since 2026122200, and the local gate,
# which ran the self-tests but not that command, stayed green).
#
#     bash .github/scripts/ci-gate-selftest.sh SECTION OUT
#
# SECTION: clara | verdict | pins | replay | negative | policy | preflight | longrun | d1 | gate | docs | handover | all.
# OUT: where the protocols go (the artifact catquizlab-gate-selftest in the CI). From the plugin's root.
set -uo pipefail
section="${1:?section}"
out="${2:?output directory}"
mkdir -p "$out"
summary() { # FILE: into the step summary of the workflow, where there is one.
    if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then cat "$1" >> "$GITHUB_STEP_SUMMARY"; fi
}

clara() {
    python3 cli/clara_bench.py --self-test --protocol "$out/negative-matrix.md" | tee "$out/clara-bench-self-test.txt" \
        && summary "$out/negative-matrix.md"
}
verdict() {
    python3 cli/load_step_verdict.py --self-test | tee "$out/load-step-verdict-self-test.txt"
}
pins() { # The fixture's pins are those of e605b2e7 in the repository's own history (#170).
    # The plugin's own history: this checkout's (CI), or CGS_GIT_DIR where the files are a copy without .git (the
    # local gate runs on the copy installed in Moodle, which lies inside Moodle's repository: never that one).
    local ref=e605b2e78797efae7aed2e190efea5b10b0a3ac5 f
    local g=(git)
    if [ -n "${CGS_GIT_DIR:-}" ]; then
        g=(git --git-dir="$CGS_GIT_DIR")
    elif [ "$(git rev-parse --show-toplevel 2>/dev/null)" != "$(pwd -P)" ]; then
        echo "pins: $(pwd -P) is not the plugin's git checkout and CGS_GIT_DIR is not given: nothing to compare with" >&2
        return 1
    fi
    if ! "${g[@]}" cat-file -e "$ref^{commit}" 2>/dev/null; then
        "${g[@]}" fetch --no-tags --depth=1 origin "$ref" || return 1
    fi
    for f in engine-pins.env engine-pins-previous.env; do
        "${g[@]}" show "$ref:.github/$f" | cmp - "tests/fixtures/clara-reference-e605b2e7/pins/$f" || return 1
        echo "pins/$f: identical with e605b2e7:.github/$f"
    done
}
replay() {
    mkdir -p "$out/reference"
    python3 cli/clara_reference.py --fixture tests/fixtures/clara-reference-e605b2e7 --out "$out/reference" \
        | tee "$out/reference/replay.txt" && summary "$out/reference/reference-replay.md"
}
negative() {
    mkdir -p "$out/reference"
    python3 cli/clara_reference.py --self-test --fixture tests/fixtures/clara-reference-e605b2e7 --out "$out/reference" \
        | tee "$out/reference/negative-control.txt" && summary "$out/reference/reference-negative-control.md"
}
policy() {
    python3 .github/scripts/test_release_policy.py 2>&1 | tee "$out/ci-policy.txt"
    python3 .github/scripts/test_ruleset_check.py 2>&1 | tee "$out/ruleset-check.txt"
    python3 .github/scripts/test_release_orchestrator.py 2>&1 | tee "$out/release-orchestrator.txt"
}
preflight() {
    bash .github/scripts/test_preflight.sh | tee "$out/preflight-smoke.txt"
}
longrun() {
    python3 -c 'import yaml' 2>/dev/null || python3 -m pip install --quiet --user --break-system-packages pyyaml
    python3 .github/scripts/test_long_run_checkpoint.py 2>&1 | tee "$out/long-run-checkpoint.txt"
}
d1() {
    python3 .github/scripts/d1_segment_row.py --self-test 2>&1 | tee "$out/d1-segment-row.txt" \
    && python3 .github/scripts/d1_cells.py self-test 2>&1 | tee "$out/d1-cells.txt" \
    && python3 .github/scripts/d1_manifest.py --self-test 2>&1 | tee "$out/d1-manifest.txt" \
    && d1_plan \
    && python3 .github/scripts/d1_compare.py --self-test 2>&1 | tee "$out/d1-compare.txt" \
    && python3 .github/scripts/d1_attribution.py --self-test 2>&1 | tee "$out/d1-attribution.txt" \
    && python3 .github/scripts/check_fixture_sizes.py --self-test 2>&1 | tee "$out/fixture-sizes.txt" \
    && python3 .github/scripts/check_fixture_sizes.py . 2>&1 | tee -a "$out/fixture-sizes.txt" \
    && (cd .github/scripts && python3 -m unittest -v test_d1_reference) 2>&1 | tee "$out/d1-reference.txt" \
    && (cd .github/scripts && python3 -m unittest -v test_d1_segment_contract) 2>&1 | tee "$out/d1-segment-contract.txt"
}
# The plan of the open cells as a dispatch would make it: the selection stated and its size given (--expect), as
# d1-attribution.yml requires. The open cells are the original matrix without the accepted ones (d1_cells.py COVERED):
# eight since the re-audit of 22.12.2026 (pgsql labbase 625/30 accepted from D1 50507193371). And the plan's refusals:
# no --expect, a wrong count — red, never a plan.
d1_plan() {
    python3 .github/scripts/d1_cells.py plan --cells missing --expect 8 2>&1 | tee "$out/d1-plan-missing.txt" || return 1
    local rc
    python3 .github/scripts/d1_cells.py plan --cells missing > "$out/d1-plan-no-expect.txt" 2>&1
    rc=$?
    if [ "$rc" -eq 0 ]; then echo "d1 plan without --expect ended 0" >&2; return 1; fi
    python3 .github/scripts/d1_cells.py plan --cells missing --expect 9 > "$out/d1-plan-wrong-expect.txt" 2>&1
    rc=$?
    if [ "$rc" -eq 0 ]; then echo "d1 plan of eight cells expecting nine ended 0" >&2; return 1; fi
    echo "d1 plan: missing with --expect 8 planned; without --expect and with --expect 9 refused" \
        | tee -a "$out/d1-plan-missing.txt"
}
gate() {
    bash .github/scripts/test_static_analysis_gate.sh | tee "$out/static-analysis-gate.txt" \
    && python3 .github/scripts/test_coverage_check.py 2>&1 | tee "$out/coverage-check.txt"
}
docs() { # README, docs and headers against version.php and the PHPUnit matrices (#202): files only.
    python3 -c 'import yaml' 2>/dev/null || python3 -m pip install --quiet --user --break-system-packages pyyaml
    python3 .github/scripts/test_docs_contract.py 2>&1 | tee "$out/docs-contract.txt"
}
handover() { # The pushed tree against the checked export (#210): every deviation red, on a repository of its own.
    python3 .github/scripts/test_handover.py 2>&1 | tee "$out/handover.txt"
}

case "$section" in
    clara | verdict | pins | replay | negative | policy | preflight | longrun | d1 | gate | docs | handover) "$section" ;;
    all)
        failed=()
        for s in clara verdict pins replay negative policy preflight longrun d1 gate docs handover; do
            echo "== $s"
            "$s" || failed+=("$s")
        done
        if [ "${#failed[@]}" -gt 0 ]; then
            echo "ci-gate-selftest: failed sections: ${failed[*]}" >&2
            exit 1
        fi
        echo "ci-gate-selftest: every section passed"
        ;;
    *) echo "unknown section: $section" >&2; exit 2 ;;
esac
