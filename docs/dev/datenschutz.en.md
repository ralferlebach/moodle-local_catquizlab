# Personal data in the plugin (#206)

[Deutsch](datenschutz.md)

Two kinds of accounts occur in the plugin. The privacy provider (`classes/privacy/provider.php`) keeps them apart:

- **Operators** created an experiment, started a run, or imported, paused, exported or explained something. This is personal data.
- **Simulated people** are accounts the plugin makes for a measurement, recognised by the reserved address `@catlab.invalid`. There is nobody behind them. No request finds them, and none deletes results with them.

## What a deletion does

| Data | Export | Deletion | Reason |
|---|---|---|---|
| Who did something: `experiment`, `run`, `preset`, `exportlog` (`usermodified`); `runlog`, `execqueue`, `provenance`, `retired`, `globalop`, `importlog` (`userid`); `classicref` (`usercreated`, `userrevoked`) | yes | account set to 0, the row stays | A measurement has to remain explicable: that something was paused, imported or excluded. Who did it is not part of that. |
| Free text given with it: `provenance.note`, `retired.note`, `globalop.reason`, `classicref.note`, `classicref.revokereason` | one's own only | emptied | May contain personal details. |
| Entries in JSON: `runlog.detail`, `attemptlog.diagnosis` (and the readable line `attemptlog.detail`) | yes | account 0, note removed, the rest unchanged | as above |
| Action trace `debug` | yes | rows deleted | For fault finding only, and deleted after days anyway. |
| Files of the plugin (`files.userid`) | through Moodle's files | account removed, the file stays | Holds measurement data, nothing about the person. |
| Deletion records `moodledata/local_catquizlab/deletions/experiment-*.jsonl` | – | account 0, note removed | The record of the deletion stays. |
| `person.moodleuserid` naming a **real** account (linked by hand) | yes | Link removed. Open sittings are cancelled, with the reason in their history. Derived result snapshots of the run are dropped. | The row stays because sittings, twins and results refer to it. The ability in it is simulated and never was the person's. |
| `person.moodleuserid` naming a simulated account | no | unchanged | Nobody's data. |

Each account is handled in one transaction. The deletion record follows after the commit, so that a request that is rolled back changes no file. Seeds, answers, estimates and frozen results do not change.

## A deletion while tests are being played

Where a real account is linked to sittings that are being played, the request waits for the lock of each of these sittings and
for the claim lock. What a worker is reporting at that moment is recorded first.

| Situation | Result |
|---|---|
| The report came first | The sitting stands as the report left it. If it was queued again, it is cancelled. |
| The report comes afterwards | Refused. Status, trace and binding stay as they are, also with a finished engine attempt. |
| A lock does not come free (15 s per sitting) | The request ends and has changed nothing. It can be made again. |
| A stopped experiment is resumed later | Sittings without an account (`account_unlinked`) stay cancelled. |

The person record, the claim on the twin and the results collected stay. Checked in `tests/privacy_race_test.php` with competing
processes on both databases.

## What leaves the site

- **Central installation (hub):** only when its address and key are set and somebody sends a run. Design, seed, simulated people and results are transferred, and no account, name or address of an operator.
- **Exports and research packages** contain no operator accounts.

## Retention

- Action trace and logs: see [log-datenschutz.md](log-datenschutz.md) (German).
- Everything else stays until the experiment or run is deleted, see [loeschen.md](loeschen.md) (German).

## A new column that names an account

It belongs in `provider::ACTORS`. `tests/privacy/provider_test.php` reads the actual schema and fails when a column `userid`, `usermodified`, `usercreated`, `userrevoked` or `moodleuserid` is not declared.
