#!/usr/bin/env bash
# The delivered archive on a site of its own (#204, #203): installed, worked with, backed up, lost, restored somewhere
# else, uninstalled and installed again. Everything it makes is its own: a copy of the Moodle code, two databases and
# two data directories, removed at the end unless KEEP=1.
#
#     MOODLE=/path/to/moodle ARCHIVE=/path/catquizlab MANIFEST=/path/manifest.json WORK=/new/dir \
#         DB=pgsql|mariadb DBHOST=127.0.0.1 DBPORT=5432 DBUSER=postgres DBPASS=… bash tools/artifact_drill.sh
#
# MOODLE is a Moodle code tree with the engine plugins (its own config.php and copy of this plugin are not used), ARCHIVE
# what tools/release_archive.py unpacked, MANIFEST its manifest. Commands that build test data come from this checkout and
# are taken out again before the archive is judged. No worker is started and nothing is downloaded.
#
# Exit code 0 when every step and every check holds. docs/dev/sicherung-wiederherstellung.md
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
: "${MOODLE:?}" "${ARCHIVE:?}" "${MANIFEST:?}" "${WORK:?}" "${DB:?}" "${DBHOST:=127.0.0.1}" "${DBPORT:?}" "${DBUSER:?}" "${DBPASS:=}"
PHP=${PHP:-php}
PGBIN=${PGBIN:-}   # e.g. /usr/lib/postgresql/16/bin/ — pg_dump and pg_restore of the server's own version
NAME="cqldrill$$"
[ ! -e "$WORK" ] || { echo "WORK exists already: $WORK" >&2; exit 2; }
mkdir -p "$WORK"
# shellcheck source=tools/site.sh
. "$HERE/tools/site.sh"
cleanup() {
    local code=$?
    if [ "${KEEP:-0}" != 1 ]; then
        drop_sites
    fi
    [ "$code" = 0 ] && echo "DRILL PASS ($DB)" || echo "DRILL FAIL ($DB, exit $code)"
    exit "$code"
}
trap cleanup EXIT

step() { echo "== $*"; }
place() { rm -rf "$WORK/$1/moodle/${PUBLIC}local/catquizlab"; cp -a "$ARCHIVE" "$WORK/$1/moodle/${PUBLIC}local/catquizlab"; }
check() { "$PHP" -d max_input_vars=5000 "$HERE/tools/drill_check.php" --config="$WORK/$1/moodle/config.php" --phase="$2" --file="$WORK/$3"; }
dev() { # a command of the checkout, on the site, and away again
    local target="$WORK/$1/moodle/${PUBLIC}local/catquizlab/cli/$2"
    cp "$HERE/cli/$2" "$target"
    "$PHP" "$target" "${@:3}"
    rm "$target"
}
delivered() { python3 "$HERE/tools/release_archive.py" --check="$WORK/$1/moodle/${PUBLIC}local/catquizlab" --manifest="$MANIFEST"; }

step "a new site with exactly the delivered files"
site a
place a
delivered a
create_db "${NAME}_a"
admin a install_database.php --agree-license --adminpass='Drill-1!' --adminemail=admin@example.com --fullname=Drill \
    --shortname=drill > "$WORK/install.txt" 2>&1 || { tail -30 "$WORK/install.txt"; exit 1; }
admin a adhoc_task.php --execute > "$WORK/adhoc.txt" 2>&1 || { tail -30 "$WORK/adhoc.txt"; exit 1; }
check a installed none
admin a upgrade.php --non-interactive 2>&1 | grep -i 'no upgrade needed'
"$PHP" "$WORK/a/moodle/${PUBLIC}local/catquizlab/cli/diagnose.php" > "$WORK/diagnose.txt" 2>&1 \
    || { [ $? -le 1 ] || { cat "$WORK/diagnose.txt"; exit 1; }; }

step "worked with: a run set up in the engine, one finished, a sitting in play"
check a foreign foreign.json
dev a e2e_prepare.php --persons=3 --name='Drill' > "$WORK/prepare.txt" 2>&1 || { tail -30 "$WORK/prepare.txt"; exit 1; }
grep -E '^runid=' "$WORK/prepare.txt"
dev a seed_progress.php --state=finished
check a working backup.json
delivered a

step "backed up: database, data directory, configuration and code, with the suite switched off in between"
case "$DB" in
    pgsql) PGPASSWORD="$DBPASS" "${PGBIN}pg_dump" -h "$DBHOST" -p "$DBPORT" -U "$DBUSER" -Fc -f "$WORK/site.dump" "${NAME}_a" ;;
    mariadb) MYSQL_PWD="$DBPASS" mariadb-dump -h "$DBHOST" -P "$DBPORT" -u "$DBUSER" --single-transaction --default-character-set=utf8mb4 \
        "${NAME}_a" > "$WORK/site.dump" ;;
esac
tar -C "$WORK/a" --exclude=data/cache --exclude=data/localcache --exclude=data/temp --exclude=data/sessions -cf "$WORK/data.tar" data
tar -C "$WORK/a/moodle/${PUBLIC}local" -cf "$WORK/plugin.tar" catquizlab
(cd "$WORK" && sha256sum site.dump data.tar plugin.tar | cut -c1-16,65-)

step "restored on another site from these three files"
site b
tar -C "$WORK/b" -xf "$WORK/data.tar"
tar -C "$WORK/b/moodle/${PUBLIC}local" -xf "$WORK/plugin.tar"
create_db "${NAME}_b"
case "$DB" in
    pgsql) PGPASSWORD="$DBPASS" "${PGBIN}pg_restore" -h "$DBHOST" -p "$DBPORT" -U "$DBUSER" --no-owner -d "${NAME}_b" "$WORK/site.dump" ;;
    mariadb) MYSQL_PWD="$DBPASS" mariadb -h "$DBHOST" -P "$DBPORT" -u "$DBUSER" --default-character-set=utf8mb4 "${NAME}_b" < "$WORK/site.dump" ;;
esac
delivered b
admin b purge_caches.php
admin b upgrade.php --non-interactive 2>&1 | grep -i 'no upgrade needed'
check b restored backup.json

step "uninstalled: nothing of it can sign in, run or be called"
admin b uninstall_plugins.php --plugins=local_catquizlab --run > "$WORK/uninstall.txt" 2>&1 || { tail -30 "$WORK/uninstall.txt"; exit 1; }
rm -rf "$WORK/b/moodle/${PUBLIC}local/catquizlab"
check b uninstalled foreign.json

step "installed again beside what the first installation left"
place b
admin b upgrade.php --non-interactive > "$WORK/again.txt" 2>&1 || { tail -30 "$WORK/again.txt"; exit 1; }
check b installed none
dev b e2e_prepare.php --persons=2 --name='Drill again' > "$WORK/prepare2.txt" 2>&1 || { tail -30 "$WORK/prepare2.txt"; exit 1; }
check b again foreign.json
