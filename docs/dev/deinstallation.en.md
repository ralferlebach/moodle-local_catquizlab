# Uninstalling and installing again (#204)

[Deutsch](deinstallation.md)

## Before

1. End or pause running experiments and wait until no worker is working any more.
2. Export the results you want to keep. **Uninstalling deletes all experiments, runs, traces and results of the suite.**
3. Back up the site, see [sicherung-wiederherstellung.en.md](sicherung-wiederherstellung.en.md).
4. Remove experiments whose traces should disappear from the engine as well with "Delete completely" first. After uninstalling, nobody knows which scales and items belonged to which run.

## What uninstalling does

| | |
|---|---|
| Accounts of simulated people (`@catlab.invalid`) | suspended, password removed, sessions ended. Not deleted, because attempts and questions refer to them. |
| Technical account `catquizlab_worker`, its keys and its role | deleted |
| Services, capabilities, tasks, settings, tables and files of the plugin | deleted |
| `moodledata/local_catquizlab`, `moodledata/catquizlab` (runtime, logs, artefacts) | deleted |

## What stays

- the course, activities, questions and scales of experiments that were not deleted completely before
- the suspended accounts
- site settings the setup switched on: web services, REST and the authentication type "Web services authentication". Other services may need them. Switch them off only if that is not so.

The accounts can be deleted later through *Users > Bulk user actions*, filter email address `@catlab.invalid`.

## Installing again

A new installation makes accounts of its own. The old ones stay suspended. Earlier results come back only by restoring the backup.

Checked on PostgreSQL and MariaDB with `tools/artifact_drill.sh`: installed, worked with, uninstalled, installed again. Foreign accounts, roles, services, keys, settings and files stayed unchanged.
