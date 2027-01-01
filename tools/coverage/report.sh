#!/usr/bin/env bash
# One PHP coverage report of everything that was measured, and its check (#205 AK03, #190 AK05). Used by the release CI and
# by tools/qs.sh, so that both say the same figure.
#
#     bash tools/coverage/report.sh --clover coverage.xml --plugin <measured copy> --vendor <Moodle's vendor> \
#         --hits DIR [--hits DIR …] --sha <commit> --out <dir> [--least 90]
#
# PHPUnit's report and the records of tools/coverage/run.sh (prepend.php) become one (merge.py), which coverage_check.py
# then holds against the checkout: every productive file, this commit's code, and at least --least percent in each
# delivered layer and in all of them together.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
CLOVER="" PLUGIN="" VENDOR="" SHA="" OUT="" LEAST=90 HITS=()
while [ $# -gt 0 ]; do
    case "$1" in
        --clover) CLOVER=$2 ;;
        --plugin) PLUGIN=$2 ;;
        --vendor) VENDOR=$2 ;;
        --hits) HITS+=(--hits "$2") ;;
        --sha) SHA=$2 ;;
        --out) OUT=$2 ;;
        --least) LEAST=$2 ;;
        *) echo "unknown: $1" >&2; exit 2 ;;
    esac
    shift 2
done
: "${CLOVER:?}" "${PLUGIN:?}" "${VENDOR:?}" "${SHA:?}" "${OUT:?}"
[ "${#HITS[@]}" -gt 0 ] || { echo "no records named (--hits)" >&2; exit 2; }
mkdir -p "$OUT"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
${PHP:-php} "$HERE/tools/coverage/lines.php" --vendor="$VENDOR" --plugin="$PLUGIN" > "$work/lines.json"
python3 "$HERE/tools/coverage/merge.py" --clover "$CLOVER" --plugin "$PLUGIN" --lines "$work/lines.json" "${HITS[@]}" \
    --out "$work/merged.xml" | tee "$OUT/merge.txt"
python3 -I "$HERE/.github/scripts/coverage_check.py" report --clover "$work/merged.xml" --installed "$PLUGIN" --repo "$HERE" \
    --sha "$SHA" --out "$OUT" --least "$LEAST"
