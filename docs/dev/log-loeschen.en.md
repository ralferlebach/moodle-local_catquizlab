# Deleting log entries of the simulation

Simulated people and the workers leave as many entries in Moodle's logs as real use does. The page "Delete log entries of the simulation" (`logcleanup.php`) deletes those before a chosen moment. It is reached from **Settings → Delete log entries …**, where the number of workers is set as well. It takes the capability `moodle/site:config`, because Moodle's log belongs to the whole site.

## Steps

1. Choose a date and time, and tick the kinds of entries to delete.
2. **Count entries** shows how many there are of each kind. Nothing has changed so far.
3. **Delete … entries for good** hands the work to the background. Deleted entries cannot be brought back.

Nothing is ever deleted automatically.

## What goes and what stays

| Kind | Table | Which entries |
|---|---|---|
| Actions of simulated people | `logstore_standard_log` | accounts with an address `@catlab.invalid`, deleted ones included |
| Requests of the workers | `logstore_standard_log` | calls of this plugin's web service functions |
| Setting up and deleting runs | `logstore_standard_log` | background work in the experiment course |
| Grade history of simulated people | `grade_grades_history` | the same accounts |
| Output of the background tasks | `task_log` | `component = local_catquizlab` only |
| Debug log of this plugin | `local_catquizlab_debug` | all |

Entries of real people stay. So do the history of the sittings and runs, decisions, exports and deletions, because the results rest on them.

## While the site is in use

- Entries are deleted in packets of at most 20,000 entries or 5 seconds, each in a transaction of its own. A packet that fails is undone together with its marker and tried again.
- The work takes one share of the common background capacity ([Course gate, capacity and packets](kurssperre-kapazitaet-pakete.en.md)). Experiments go on.
- Progress is shown on the page and under "At work now". A later deletion replaces one that is still running.
- What is written after the confirmation is never affected.

## Disk space

After the deletion the database keeps the space and uses it again. The files get smaller only through `VACUUM (FULL, ANALYZE)` (PostgreSQL) or `OPTIMIZE TABLE` (MariaDB, MySQL). The page shows the size, the free part and the finished statement. It does not run it, because it locks the table.

## Tests

`tests/log_cleanup_test.php`: what goes and what stays, each kind on its own, packets and a forced failure, refused input, the statement for each database. `tests/playwright/logcleanup.spec.js`: count, look, delete only after the confirmation; a foreign account and a missing session key are refused.
