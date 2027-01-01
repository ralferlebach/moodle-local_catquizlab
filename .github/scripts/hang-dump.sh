#!/bin/bash
# One process and lock dump of a job that hangs or failed (#188 AK04): written before anything is stopped or cleaned up,
# so that a stall like restart_changed (0.7.98 gate, UI-E2E moodle5: a synchronous php CLI call silent for 29 minutes,
# cause not found) is diagnosed the next time it happens instead of being retried blind. Reads only; stops nothing.
#
#   hang-dump.sh --out FILE [--tag TEXT] [--match REGEX] [--port N] [--log FILE]
#                [--db pgsql|mariadb|none] [--dbname N] [--dbhost H] [--dbuser U]   (password: PGPASSWORD / MYSQL_PWD)
#
# What it records: the process tree of the matching processes (php, node, browsers by default) with state, wait
# channel and system call; the sockets of the web server's port; the database's sessions, who blocks whom and the
# advisory or InnoDB locks; memory, disk and the kernel's OOM lines; the tail of the web server log. Every command is
# bounded (timeout), a part that cannot be read is said as such, and the dump is appended, never truncated.
set -uo pipefail

out=""
tag="dump"
match='php|node|playwright|chrom|apache2|php-fpm'
port=""
log=""
db=none
dbname=moodle
dbhost=127.0.0.1
dbuser=""
while [ $# -gt 0 ]; do
    case "$1" in
        --out) out="$2"; shift 2 ;;
        --tag) tag="$2"; shift 2 ;;
        --match) match="$2"; shift 2 ;;
        --port) port="$2"; shift 2 ;;
        --log) log="$2"; shift 2 ;;
        --db) db="$2"; shift 2 ;;
        --dbname) dbname="$2"; shift 2 ;;
        --dbhost) dbhost="$2"; shift 2 ;;
        --dbuser) dbuser="$2"; shift 2 ;;
        *) echo "hang-dump: unknown argument $1" >&2; exit 2 ;;
    esac
done
[ -n "$out" ] || { echo "hang-dump: --out is required" >&2; exit 2; }
mkdir -p "$(dirname "$out")"
# Lists are cut with sed, which reads on to the end: head closes the pipe, and grep says "write error: Broken pipe".
t() { timeout 10 "$@" 2>&1; }

{
    echo "== $(date -u +%FT%TZ) $tag"
    echo "-- processes (pid ppid etimes stat wchan args), matching /$match/:"
    t ps -eo pid,ppid,etimes,stat,wchan:24,args --sort=start_time | grep -E "$match" | grep -v -e grep -e hang-dump \
        | cut -c1-240 | tail -80
    for pid in $(t ps -eo pid,args | grep -E "$match" | grep -v -e grep -e hang-dump | awk '{print $1}' | sed -n '1,40p'); do
        [ -r "/proc/$pid/status" ] || continue
        state=$(awk '/^State/ {print $2, $3}' "/proc/$pid/status" 2>/dev/null)
        echo "-- pid $pid: $state, wchan $(cat "/proc/$pid/wchan" 2>/dev/null), syscall $(cat "/proc/$pid/syscall" 2>/dev/null | cut -c1-80)"
        echo "   $(tr '\0' ' ' < "/proc/$pid/cmdline" 2>/dev/null | cut -c1-200)"
    done
    if [ -n "$port" ]; then
        echo "-- sockets on :$port:"
        t ss -tanp 2>/dev/null | grep ":$port" | sed -n '1,40p'
    fi
    case "$db" in
        pgsql)
            q() { t psql -h "$dbhost" -U "${dbuser:-postgres}" -d "$dbname" -Atc "$1"; }
            echo "-- pg_stat_activity ($dbname):"
            q "select pid, state, wait_event_type, wait_event, now() - xact_start, now() - query_start, left(query, 160)
               from pg_stat_activity where datname = current_database() order by xact_start nulls last"
            echo "-- blocked by:"
            q "select pid, pg_blocking_pids(pid), left(query, 200) from pg_stat_activity
               where cardinality(pg_blocking_pids(pid)) > 0"
            echo "-- advisory and relation locks not granted:"
            q "select pid, locktype, relation::regclass, objid, mode, granted from pg_locks
               where locktype = 'advisory' or not granted"
            ;;
        mariadb)
            q() { t mariadb -h "$dbhost" -u "${dbuser:-root}" -D "$dbname" -e "$1" 2>&1 || t mysql -h "$dbhost" -u "${dbuser:-root}" -D "$dbname" -e "$1"; }
            echo "-- processlist:"
            q "select id, user, command, time, state, left(info, 160) from information_schema.processlist order by time desc"
            echo "-- lock waits:"
            q "select * from information_schema.innodb_lock_waits" 2>/dev/null || true
            q "select * from performance_schema.data_lock_waits" 2>/dev/null || true
            echo "-- named locks (GET_LOCK):"
            q "select * from performance_schema.metadata_locks where object_type = 'USER LEVEL LOCK'" 2>/dev/null || true
            ;;
    esac
    echo "-- memory and disk:"
    t free -m
    t df -Pm "${GITHUB_WORKSPACE:-$PWD}" /tmp
    echo "-- kernel OOM lines (if readable):"
    t dmesg 2>/dev/null | grep -iE 'out of memory|oom-kill|killed process' | tail -5 || echo "(dmesg not readable)"
    if [ -n "$log" ]; then
        echo "-- $log, last lines (modified $(date -u -r "$log" +%FT%TZ 2>/dev/null || echo never)):"
        tail -n 8 "$log" 2>/dev/null | cut -c1-220
    fi
} >> "$out"
echo "hang-dump: $tag -> $out"
