# Backup, restore and going back to the old version (#204)

[Deutsch](sicherung-wiederherstellung.md)

**A Moodle course backup is not enough.** Experiments, runs, simulated people, traces and results belong to the site, not to a course. Always back up the whole site.

## What belongs together

| Part | Contains | Without it |
|---|---|---|
| Database | all data of the suite, the engine and Moodle, including settings and service keys | nothing can be restored |
| `moodledata` (without `cache`, `localcache`, `temp`, `sessions`) | exports, research packages, artefacts, deletion records, the workers' runtime | files are missing; the runtime can be set up again |
| Code: Moodle, this plugin, the three engine plugins | exactly the versions that were measured with | an upgrade is needed, the measurement may not be comparable |
| `config.php` | access to the database, address | |

## Backing up

1. Switch the suite's master switch off (*Settings > Enable experiment runs*). No new sittings are handed out.
2. Wait until the running ones have ended (page *Operations*). If you have to back up at once, see "Sittings in play during the backup".
3. Switch maintenance mode on: `php admin/cli/maintenance.php --enable`
4. Back up database, `moodledata`, code and `config.php`:

```bash
pg_dump -Fc -f site.dump moodle                                       # PostgreSQL, pg_dump of the server's version
mariadb-dump --single-transaction --default-character-set=utf8mb4 moodle > site.sql   # MariaDB/MySQL
tar --exclude=moodledata/cache --exclude=moodledata/localcache --exclude=moodledata/temp \
    --exclude=moodledata/sessions -cf data.tar moodledata
```

5. Note the checksums (`sha256sum`), set maintenance mode and master switch back.

The backup contains service keys. Keep it like a password.

## Restoring

1. Put code, `config.php` and `moodledata` in their place, load the database.
2. `php admin/cli/purge_caches.php`, then `php admin/cli/upgrade.php`. Expected: no upgrade needed.
3. Check before switching the suite on:
   - *Operations*: access and runtime are in order. On another server, have the runtime set up again.
   - If the site's address has changed, adapt the address of the workers.
   - **If the old site is still running, renew the service key:** *Site administration > Server > Web services > Manage tokens*, delete the key of `catquizlab_worker`, then *Operations > Set up access*. Otherwise the same key is valid on both.
4. Switch the master switch on.

### Sittings in play during the backup

Their worker does not exist on the restored site. The maintenance takes the sitting back after its deadline, closes the account and hands it out again. A late report of the old worker is refused. There are no duplicate results.

## Back to the previous version

**Moodle cannot downgrade a database.** The way back is the backup from before the upgrade, complete: database, `moodledata` and code together. Putting only the old code in place leads to an error from Moodle, not to a running site.

What was measured after the backup is lost. Export it as a research package first.

## Evidence

`tools/artifact_drill.sh` does this on a site of its own: install the delivery, work with it, back it up, restore it on a second site, compare every table and file, take up the interrupted sitting. It runs on PostgreSQL and MariaDB, locally and in CI, and touches no existing site.
