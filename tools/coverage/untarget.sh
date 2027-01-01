#!/usr/bin/env bash
# For a measured copy of the plugin, never for the checkout: takes "@covers …" and the attributes that say the same out of its tests (#205).
#
#     bash tools/coverage/untarget.sh /path/to/moodle/public/local/catquizlab
#
# A test that names what it covers is counted by PHPUnit for that alone; what it executes and checks on the way there
# is reported as never executed. The pages and commands of the measured site are counted for everything they execute, so
# one report of both would mean two different things by "covered". Tests that cover nothing by their own word
# (@coversNothing) stay that way.
set -euo pipefail

COPY=${1:?the plugin directory of the measured copy}
# The checkout is the tree this script lies in. A ".git" in the copy says nothing: moodle-plugin-ci copies it along, and the
# coverage cell of the release CI stopped here (29.12.2026).
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)"
[ "$(cd "$COPY" && pwd -P)" != "$HERE" ] || { echo "This is the checkout, not a copy of it: $COPY" >&2; exit 2; }
[ -d "$COPY/tests" ] || { echo "No tests in $COPY" >&2; exit 2; }
TARGET='^\s*(\*\s*@covers\s|#\[.*\bCovers(Class|ClassesThat[A-Za-z]*|Function|Method|Namespace|Trait)\b)'
before=$(grep -rE "$TARGET" "$COPY/tests" --include='*.php' | wc -l)
grep -rlE "$TARGET" "$COPY/tests" --include='*.php' | xargs -r sed -i -E "/$TARGET/d"
echo "$before targets taken out of $COPY/tests"
