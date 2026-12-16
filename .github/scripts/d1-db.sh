#!/usr/bin/env bash
# D1: the database's own figures per step, and its state between segments (#183 DoD03: rows, bytes, DB time).
#
#   d1-db.sh DB enable               statement statistics on: PostgreSQL pg_stat_statements (preloaded, the service
#                                    container restarted), MariaDB performance_schema (statement digests); checked after
#   d1-db.sh DB begin NAME OUTDIR    a step starts: the statistics reset, the server's byte counters read
#   d1-db.sh DB end NAME OUTDIR      a step ended: NAME-sqlstats.json - per SQL fingerprint calls, rows (PostgreSQL:
#                                    rows returned or affected; MariaDB: rows sent and examined), time, and bytes as the
#                                    server counts them (PostgreSQL: shared buffers hit and read x 8 KiB - pages touched,
#                                    not bytes sent; MariaDB: Bytes_sent/Bytes_received of the server, all clients)
#   d1-db.sh DB dump FILE            the database to FILE (segments, #172's checkpoint format: moodle.dump)
#   d1-db.sh DB restore FILE         the database from FILE
#
# DB is pgsql or mariadb, the service container on 127.0.0.1 (acceptance-setup.sh's credentials), found by its image
# (D1_PG_IMAGE, default postgres:16; D1_MARIADB_IMAGE, default mariadb:10.11). Every command fails
# (exit 1) when it cannot do its part: a step without its statistics is a red step, not a step without rows.
set -euo pipefail

db="${1:?pgsql or mariadb}"
cmd="${2:-}"
case "$db" in
    pgsql) image="${D1_PG_IMAGE:-postgres:16}" ;;
    mariadb) image="${D1_MARIADB_IMAGE:-mariadb:10.11}" ;;
    *) echo "d1-db.sh: unknown database '$db'" >&2; exit 2 ;;
esac
cid="$(docker ps -q --filter "ancestor=$image" | head -1)"
if [ -z "$cid" ]; then
    echo "d1-db.sh: no $image service container" >&2
    exit 1
fi
pg() { docker exec -i "$cid" psql -U postgres -d moodle -v ON_ERROR_STOP=1 -At "$@"; }
my() { docker exec -i "$cid" mariadb -uroot -proot -N -B "$@"; }

waitready() {
    for _ in $(seq 1 60); do
        if [ "$db" = pgsql ]; then
            docker exec "$cid" pg_isready -U postgres > /dev/null 2>&1 && return 0
        else
            docker exec "$cid" healthcheck.sh --connect --innodb_initialized > /dev/null 2>&1 && return 0
        fi
        sleep 2
    done
    echo "d1-db.sh: $db not ready after the restart" >&2
    return 1
}

case "$cmd" in
    enable)
        if [ "$db" = pgsql ]; then
            docker exec "$cid" psql -U postgres -v ON_ERROR_STOP=1 -c \
                "ALTER SYSTEM SET shared_preload_libraries = 'pg_stat_statements'" > /dev/null
            docker restart "$cid" > /dev/null
            waitready
            # The module's own setting only once the module is loaded: before, PostgreSQL 15+ refuses it as an
            # unrecognised parameter (CI run 134224899386: every PostgreSQL cell stopped here). It is reloadable.
            docker exec "$cid" psql -U postgres -v ON_ERROR_STOP=1 -c \
                "ALTER SYSTEM SET pg_stat_statements.track = 'all'" > /dev/null
            docker exec "$cid" psql -U postgres -v ON_ERROR_STOP=1 -c 'SELECT pg_reload_conf()' > /dev/null
            pg -c 'CREATE EXTENSION IF NOT EXISTS pg_stat_statements' > /dev/null
            # The reload is a signal: read back from a new session until it shows (at most 20 s).
            for _ in $(seq 1 10); do
                [ "$(pg -c 'SHOW pg_stat_statements.track')" = all ] && break
                sleep 2
            done
            test "$(pg -c 'SHOW pg_stat_statements.track')" = all
            test "$(pg -c "SELECT count(*) FROM pg_extension WHERE extname = 'pg_stat_statements'")" = 1
            pg -c 'SELECT count(*) FROM pg_stat_statements' > /dev/null
        else
            docker exec "$cid" sh -c 'printf "[mysqld]\nperformance_schema=ON\nperformance-schema-consumer-statements-digest=ON\n" \
                > /etc/mysql/conf.d/d1-statements.cnf'
            docker restart "$cid" > /dev/null
            waitready
            test "$(my -e "SELECT @@performance_schema")" = 1
            my -e 'SELECT COUNT(*) FROM performance_schema.events_statements_summary_by_digest' > /dev/null
        fi
        echo "d1-db.sh: statement statistics on ($db)"
        ;;
    begin)
        name="${3:?step}"; out="${4:?outdir}"
        mkdir -p "$out"
        if [ "$db" = pgsql ]; then
            pg -c 'SELECT pg_stat_statements_reset()' > /dev/null
            echo '{}' > "$out/$name-sqlbytes-before.json"
        else
            my -e 'TRUNCATE TABLE performance_schema.events_statements_summary_by_digest'
            my -e "SELECT CONCAT('{', GROUP_CONCAT(CONCAT('\"', VARIABLE_NAME, '\":', VARIABLE_VALUE)), '}')
                   FROM information_schema.GLOBAL_STATUS WHERE VARIABLE_NAME IN ('BYTES_SENT', 'BYTES_RECEIVED')" \
                > "$out/$name-sqlbytes-before.json"
        fi
        ;;
    end)
        name="${3:?step}"; out="${4:?outdir}"
        test -f "$out/$name-sqlbytes-before.json"
        if [ "$db" = pgsql ]; then
            pg -c "SELECT json_build_object('db', 'pgsql', 'step', '$name',
                     'bytes_note', 'shared buffers hit + read x 8192: pages touched, not bytes sent',
                     'statements', COALESCE(json_agg(s ORDER BY s.total_ms DESC), '[]'::json))
                   FROM (SELECT queryid::text AS fingerprint, calls, rows, round(total_exec_time::numeric, 3) AS total_ms,
                                round(mean_exec_time::numeric, 3) AS mean_ms,
                                (shared_blks_hit + shared_blks_read) * 8192 AS buffer_bytes,
                                shared_blks_read * 8192 AS read_bytes, left(query, 300) AS sql
                           FROM pg_stat_statements WHERE dbid = (SELECT oid FROM pg_database WHERE datname = 'moodle')) s" \
                > "$out/$name-sqlstats.json"
        else
            my -e "SELECT JSON_OBJECT('db', 'mariadb', 'step', '$name',
                     'bytes_before', JSON_EXTRACT('$(cat "$out/$name-sqlbytes-before.json")', '$'),
                     'bytes_after', (SELECT JSON_OBJECTAGG(VARIABLE_NAME, VARIABLE_VALUE) FROM information_schema.GLOBAL_STATUS
                                     WHERE VARIABLE_NAME IN ('BYTES_SENT', 'BYTES_RECEIVED')),
                     'bytes_note', 'Bytes_sent/Bytes_received of the whole server in the step (all clients)',
                     'statements', COALESCE((SELECT JSON_ARRAYAGG(JSON_OBJECT('fingerprint', DIGEST, 'calls', COUNT_STAR,
                          'rows_sent', SUM_ROWS_SENT, 'rows_examined', SUM_ROWS_EXAMINED,
                          'total_ms', ROUND(SUM_TIMER_WAIT / 1000000000, 3), 'sql', LEFT(DIGEST_TEXT, 300)))
                        FROM performance_schema.events_statements_summary_by_digest WHERE SCHEMA_NAME = 'moodle'), JSON_ARRAY()))" \
                > "$out/$name-sqlstats.json"
        fi
        python3 - "$out/$name-sqlstats.json" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
n = len(d.get('statements') or [])
if n == 0:
    sys.exit(f'd1-db.sh: no statement statistics in {sys.argv[1]} - the step ran no SQL, or the statistics are off')
print(f'd1-db.sh: {n} SQL fingerprints in the step')
PY
        ;;
    dump)
        file="${3:?file}"
        if [ "$db" = pgsql ]; then
            docker exec "$cid" pg_dump -U postgres -Fc moodle > "$file"
        else
            docker exec "$cid" mariadb-dump -uroot -proot --single-transaction --routines moodle | gzip -1 > "$file"
        fi
        test -s "$file"
        ;;
    restore)
        file="${3:?file}"
        test -s "$file"
        if [ "$db" = pgsql ]; then
            docker cp "$file" "$cid:/tmp/moodle.dump"
            docker exec "$cid" pg_restore -U postgres -d moodle --clean --if-exists --no-owner /tmp/moodle.dump
            # A restore carries no planner statistics: gathered before the next segment plays (acceptance.yml, #172).
            docker exec "$cid" vacuumdb -U postgres --analyze-only -d moodle
        else
            gunzip -c "$file" | docker exec -i "$cid" mariadb -uroot -proot moodle
            docker exec "$cid" mariadb-check -uroot -proot --analyze moodle > /dev/null
        fi
        ;;
    *)
        echo "usage: d1-db.sh pgsql|mariadb enable|begin|end|dump|restore ..." >&2
        exit 2
        ;;
esac
