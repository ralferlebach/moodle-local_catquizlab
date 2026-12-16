# The load guard's contract (#189) — English summary

As of build 2026121600 (16.12.2026). The German decision paper `lastindikatoren-entscheidungsvorlage.md` is the
detailed reference; this page states the contract the code keeps, for English-speaking operators and reviewers.

## What the guard does

- The guard (`worker_capacity::evaluate()`) halves the number of workers that may claim new sittings when, in its window
  (`loadguard_window`, default 300 s), at least `loadguard_minfailures` (default 5) capacity events happened and their
  share reached `loadguard_share` (default 20 %). It lifts itself after `loadguard_cooldown` (default 600 s) without new
  trips. Sittings being played are never interrupted; only new claims are limited.
- It counts **events** of the lab's history: `failures` are `failed` and `recovered` events with a capacity cause
  (`circuit_breaker::CAPACITY_CAUSES`), `executions` are finished entries (`collected`, `failed`); the share is
  `failures / (executions + failures)`. The same execution recovered three times counts three times. The view sets the
  per-execution count beside it (`guard_metrics`), labelled as a comparison the guard does not use.
- **Unknown is not zero.** When nothing was counted for the window the view says "unknown, not counted for this window"
  (EN) / "unbekannt, für dieses Fenster nicht gezählt" (DE); unique persisted answers are not in the lab's history and
  stay "unknown" — never estimated.
- A person with `moodle/site:config` may release a tripped guard by hand, with a reason and a confirmation (POST, session
  key), recorded in the site log (`loadguard_released`) and the lifecycle log; a guard that trips again within its
  probation cannot be released again until `noreleaseuntil`. Nothing is switched off or raised by the release.

## Native load indicators — diagnostic only

- Load average, PHP CPU time, wall time, PHP memory, this request's database counters and the database's connections
  (`native_telemetry`), each with its unit and scope; never normalised by a CPU count (none is read or assumed). Missing
  or failing values are `unsupported`, `error`, `reset` or `unknown`, never 0.
- Taken centrally at most every 60 s by one reader under a lock (no wait for others: they get the last state with its
  age); figures of the guard's breakdown cached per window (`guard_metrics::TTL`). No poll per worker, answer or
  heartbeat; no history table; no full scan.
- **The guard and the claim read none of these figures.** The page says so ("Diagnostic only: the guard and the claim do
  not use these figures." / "Nur zur Diagnose: Schutz und Vergabe verwenden diese Angaben nicht.").

## Who sees what

| Surface | Shown to | Not shown to |
|---|---|---|
| Load guard: limits, count, thresholds, last release (progress page, "Load guard") | anyone who may open the lab's pages (`local/catquizlab:manage` and `:view`) | — |
| Native load indicators and the guard's breakdown | `local/catquizlab:execute` | people who may not run experiments |
| Release form | `moodle/site:config`, and only while a release is allowed | everyone else; a forged POST without the session key is refused |

## Tests

- `tests/native_telemetry_test.php`, `tests/guard_metrics_test.php`, `tests/loadguard_release_test.php` (PHPUnit).
- `tests/behat/operations_ui.feature` (16.12.2026): the guard explained to an operator — native indicators, database,
  PHP cost, the diagnostic sentence — with the accessibility rules (axe, WCAG 2.1 AA); kept from a person without the
  right to run (no native section, no release form); the same in German.

## What is not decided here

A preventive admission stage below the operator's limit (decision paper §3) is an option, not implemented; it needs
the operator's separate approval and a per-answer count the history does not hold today.
