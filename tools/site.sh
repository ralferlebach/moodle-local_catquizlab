#!/usr/bin/env bash
# A Moodle site of its own for a check: code, databases and data directories that belong to nobody else (#204, #205).
# Sourced by tools/artifact_drill.sh and tools/coverage/run.sh, which set
#   MOODLE (code tree with the engine plugins), WORK, NAME, DB, DBHOST, DBPORT, DBUSER, DBPASS, PHP, PGBIN and
#   SITE_CONFIG (more lines for config.php, may be empty).
# shellcheck disable=SC2034,SC2154
if [ -d "$MOODLE/public" ]; then PUBLIC=public/; else PUBLIC=""; fi

sql() { # a statement on the server, no database chosen
    case "$DB" in
        pgsql) PGPASSWORD="$DBPASS" psql -qAt -h "$DBHOST" -p "$DBPORT" -U "$DBUSER" -d postgres -v ON_ERROR_STOP=1 -c "$1" ;;
        mariadb) MYSQL_PWD="$DBPASS" mariadb -h "$DBHOST" -P "$DBPORT" -u "$DBUSER" -N -e "$1" ;;
    esac
}
create_db() {
    case "$DB" in
        pgsql) sql "CREATE DATABASE $1 ENCODING 'UTF8' TEMPLATE template0" ;;
        mariadb) sql "CREATE DATABASE $1 DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" ;;
    esac
}
site() { # name of the site (a or b): code tree, data directory and configuration
    local dir="$WORK/$1"
    mkdir -p "$dir/data"
    # Hard links: the code is not changed, only the plugin's directory and config.php are the drill's own.
    cp -al "$MOODLE" "$dir/moodle"
    rm -rf "$dir/moodle/${PUBLIC}local/catquizlab" "$dir/moodle/config.php" "$dir/moodle/.git"
    cat > "$dir/moodle/config.php" <<EOF
<?php
unset(\$CFG);
global \$CFG;
\$CFG = new stdClass();
\$CFG->dbtype = '$DB';
\$CFG->dblibrary = 'native';
\$CFG->dbhost = '$DBHOST';
\$CFG->dbname = '${NAME}_$1';
\$CFG->dbuser = '$DBUSER';
\$CFG->dbpass = '$DBPASS';
\$CFG->prefix = 'mdl_';
\$CFG->dboptions = ['dbport' => '$DBPORT'$([ "$DB" = mariadb ] && echo ", 'dbcollation' => 'utf8mb4_unicode_ci'")];
\$CFG->wwwroot = '${SITE_URL:-http://127.0.0.1:1}';
\$CFG->dataroot = '$dir/data';
\$CFG->admin = 'admin';
\$CFG->directorypermissions = 02770;
\$CFG->noemailever = true;
\$CFG->debug = E_ALL;
\$CFG->debugdisplay = 1;
\$CFG->debug_developer_use_pretty_exceptions = false;
${SITE_CONFIG:-}
require_once(__DIR__ . '/lib/setup.php');
EOF
}
admin() { "$PHP" -d max_input_vars=5000 "$WORK/$1/moodle/admin/cli/$2" "${@:3}"; }
drop_sites() { # databases and directories of the sites a and b
    sql "DROP DATABASE IF EXISTS ${NAME}_a" || true
    sql "DROP DATABASE IF EXISTS ${NAME}_b" || true
    chmod -R u+w "$WORK" 2>/dev/null || true
    rm -rf "$WORK"
}
