# Measuring again: sittings without a result started anew (#215)

A sitting can end without a result: all its attempts are used up, the activity's time limit closed it, or the engine reported an
error. The page "Measure again from the first question" (`remeasure.php`) puts such sittings back into the queue once somebody
has chosen and confirmed them.

It opens from an experiment's progress, from a run's diagnostics (also from each row) and from the recovery advice.

## What can be chosen

| End | Can be chosen | Why |
|---|---|---|
| failed for good | yes | no result, no retry left |
| collected, ended technically by the time limit or an engine error | yes | does not count as a result |
| regular | never | it is the result |
| on hold, decided by a person, incomplete, closed by somebody, unclear | no, counted apart | needs a decision first |
| running, waiting, trace still missing, cancelled | no | not over yet, or ended on purpose |

"Retry" and "Continue" are something else: they go on where a sitting stopped.

## What can stand in the way

A sitting is measured again only under conditions shown to be the same. The preview names the obstacle of each one: experiment
being deleted, run cancelled or halted, activity gone, setup incomplete, no seeds, engine version changed or not on record,
engine rules changed or not on record, test settings differ, item pool incomplete or changed, account no longer the simulated
one, no profile, more than one engine attempt bound, finishing work open, already approved, already measured again three times.

## How it goes

1. The preview only reads. It counts each sitting once and takes a fingerprint of the eligible ones: state, execution, engine
   attempt and number of measurements.
2. The confirmation needs a reason, `POST`, the session key and the `execute` right. Under a lock for the experiment the preview is
   made again; if the fingerprint differs, nothing happens.
3. The approvals and the background work (`mass_chain`, phase `remeasure`, 25 to a packet) are stored in one commit. The first
   packet is worked at once.
4. For each sitting, under its own lock and in one transaction: check again, keep the earlier state in
   `local_catquizlab_remeasure`, retire the engine attempt, delete the person's estimates in the run's context, queue it, reopen
   the run. If something has changed, the approval is refused with the reason.

The same confirmation sent twice changes nothing. If a process dies, the next packet goes on from the same place. Pause and stop
hold the work, the approvals stay. The experiment joins the end of the execution line and displaces none that is running. A run is
over only when none of its approvals is open.

## The same answers

A simulated person's answer to an item depends only on the seed, the twin (schema 2) or person (schema 1), and the item. An item
met in both measurements is therefore answered the same, partial credit included. Which items an adaptive test asks may differ. The
exports show both: `commonitems`, `sameanswers` and `itemsequence` (`same`, `prefix`, `different`).

## A new account, the same person

The engine remembers for each Moodle account which items it has seen and weighs them down, for ten days by default
(`lasttimeplayedpenalty`). With the same account a new adaptive measurement therefore avoided exactly the items of the first one:
in the real check of 31.12.2026 the two had none in common. It would have been another test than the one it stands in for.

So every new generation of a sitting gets a new simulated account, when it is measured again and when it is discarded and
started again. Person, twin, ability, profile and seeds stay, and the answers depend on nothing else. The earlier account stays
closed, keeps its attempts and is deleted with the run. After that the first five items and their answers were the same in the
same check (`prefix`).

## Results

At most one measurement counts for each place in the design, and the denominator stays the same. The export by sitting has the
columns `remeasurements`, `originalend` and `itemsequence`; the level `remeasurement` and the table `remeasurements` of the
research package put the earlier and the new measurement side by side. Stored exports and snapshots do not change; new queries are
computed anew because the run's revision has changed.

## Checks

- `tests/remeasure_test.php`: 12 runs of 1000 sittings with 31 technical ends, a choice of more than 200, every obstacle, the
  confirmation, a pause, a mixed outcome, the same answers under schema 1 and 2, the exports.
- `tests/remeasure_race_test.php`: four confirmations at once, a killed process, a lock held elsewhere, a stop in between.
- `tests/playwright/remeasure.spec.js`: use by keyboard, a narrow screen, rights and session key.
- `cli/timeout_recovery_check.php --remeasure`: a real worker, a real time limit, classical and adaptive.
