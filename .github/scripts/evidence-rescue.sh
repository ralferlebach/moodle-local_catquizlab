#!/bin/bash
# Secure a job's evidence before anything is cleaned up, and resume where it stopped (#188 AK04, DoD03).
#
# The 0.7.98 gate lost a green UI-E2E run (moodle53, 88/88) because the disk ran full while its evidence was copied,
# and the run had to be repeated to get the evidence back. This copies what <list> names (one file or directory per
# line) into <dest>, file by file, each only when there is room for it plus a reserve; a file that does not fit is not
# lost: its size, its SHA-256 and its last lines (when they fit) are recorded and it is listed in <dest>/PENDING.tsv.
# Called again — after space was freed, or in a re-run of the step — it copies only what is still missing (a file
# already copied with the same size is kept), so that nothing is played again to get the evidence. Nothing in <list>
# is ever removed or changed.
#
#   evidence-rescue.sh <list> <dest> [--reserve-mib N]
#
# <dest>/INDEX.tsv: status (saved, pending, missing), bytes, sha256, source path. Exit 0 when every file is saved;
# 3 when some are pending (owned-cleanup.sh then keeps the job's temporary directory); 2 on a usage error.
# EVIDENCE_FAKE_FREE_MIB replaces the measured free space (smoke test, a simulated ENOSPC).
set -uo pipefail
list="${1:?list of evidence paths}"
dest="${2:?evidence directory}"
shift 2
reserve=64
while [ $# -gt 0 ]; do
    case "$1" in
        --reserve-mib) reserve="$2"; shift 2 ;;
        *) echo "evidence-rescue: unknown argument $1" >&2; exit 2 ;;
    esac
done
[ -r "$list" ] || { echo "evidence-rescue: no list $list" >&2; exit 2; }
mkdir -p "$dest" || exit 2
index="$dest/INDEX.tsv"
pending="$dest/PENDING.tsv"
: > "$pending.new"
: > "$index.new"

free_mib() {
    if [ -n "${EVIDENCE_FAKE_FREE_MIB:-}" ]; then echo "$EVIDENCE_FAKE_FREE_MIB"; return; fi
    df -Pm "$dest" | awk 'NR == 2 {print $4}'
}

saved=0
waiting=0
missing=0
record() { printf '%s\t%s\t%s\t%s\n' "$1" "$2" "$3" "$4" >> "$index.new"; }

copy_one() {
    local src="$1" target="$2" bytes need sum
    bytes=$(stat -c %s "$src" 2>/dev/null || echo 0)
    if [ -f "$target" ] && [ "$(stat -c %s "$target" 2>/dev/null)" = "$bytes" ]; then
        record saved "$bytes" "$(sha256sum < "$target" | cut -c1-64)" "$src"
        saved=$((saved + 1))
        return
    fi
    need=$(( (bytes + 1048575) / 1048576 + reserve ))
    if [ "$(free_mib)" -ge "$need" ] && mkdir -p "$(dirname "$target")" && cp -p -- "$src" "$target.part" 2>/dev/null \
            && mv -f -- "$target.part" "$target"; then
        record saved "$bytes" "$(sha256sum < "$target" | cut -c1-64)" "$src"
        saved=$((saved + 1))
        return
    fi
    rm -f -- "$target.part"
    sum=$(timeout 120 sha256sum < "$src" 2>/dev/null | cut -c1-64)
    record pending "$bytes" "${sum:-unknown}" "$src"
    printf '%s\t%s\n' "$src" "$target" >> "$pending.new"
    waiting=$((waiting + 1))
    # What still fits: the last lines of a text file, so that the reason of a failure is not lost with the file.
    if [ "$(free_mib)" -ge 1 ] && grep -Iq . "$src" 2>/dev/null; then
        mkdir -p "$dest/pending-tails"
        tail -c 65536 -- "$src" > "$dest/pending-tails/$(basename "$target").tail" 2>/dev/null \
            || rm -f -- "$dest/pending-tails/$(basename "$target").tail"
    fi
}

while IFS= read -r path || [ -n "$path" ]; do
    [ -n "$path" ] || continue
    case "$path" in '#'*) continue ;; esac
    if [ -d "$path" ]; then
        base=$(basename "$path")
        while IFS= read -r -d '' file; do
            copy_one "$file" "$dest/$base/${file#"$path"/}"
        done < <(find "$path" -type f -print0 2>/dev/null | sort -z)
    elif [ -f "$path" ]; then
        copy_one "$path" "$dest/$(basename "$path")"
    else
        record missing 0 - "$path"
        missing=$((missing + 1))
    fi
done < "$list"

mv -f -- "$index.new" "$index"
if [ -s "$pending.new" ]; then mv -f -- "$pending.new" "$pending"; else rm -f -- "$pending.new" "$pending"; fi
echo "evidence-rescue: ${saved} saved, ${waiting} pending (no room: see $pending), ${missing} not there -> $dest"
[ "$waiting" -eq 0 ] || exit 3
exit 0
