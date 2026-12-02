# Sperren und ihre Reihenfolge (R2-P0-2, seit 0.7.94)

Alle Sperren laufen über Moodles Lock-Factory (`\core\lock\lock_config::get_lock_factory()`). Stand: Quelltext 0.7.94,
erhoben mit `grep -rn "sitting_lock::run\|get_lock_factory(" classes cli`.

## Die Sperren

| Factory / Ressource | Wer | Wartezeit |
|---|---|---|
| `local_catquizlab_attempt` / `attempt<id>` (`sitting_lock`) | bind, oracle_answer, job_complete, collect, host_reconciliation, attempt_scheduler (Reclaim, Reset, Reopen), sitting_recovery, Sweep `resume_cleanup`, `cli/param_cleanup.php` | 0 bzw. `COLLECT_WAIT`; `cli/param_cleanup.php` 5 s |
| `local_catquizlab_claim` / `claim` | `job_claim` | `LOCK_TIMEOUT` |
| `local_catquizlab_claim` / `claim` | `experiment_stop` | 10 s; ohne Lock wird trotzdem gestoppt |
| `local_catquizlab_claim` / `claim` | `attempt_collector::cleanup_params()` | **0 s (try-lock)**; belegt → `deferred:claim-lock-busy` |
| `local_catquizlab_queue` / `advance` | `execution_queue::take_turn()` (aus dem Claim), Tick, `take_front()` | 5 s bzw. 30 s |
| `local_catquizlab_queue` / `enqueue` | Einreihen | 10 s |
| `local_catquizlab_loadguard` / … | Kapazität (evaluate 0 s, release 10 s, drain 5 s) | — |
| `local_catquizlab_prepare`, `_resume`, `_metadata`, `_setup` | Vorbereitung, Fortsetzen, Metadaten, Setup | — |

## Reihenfolge

Verschachtelt werden nur diese Paare:

1. **Bearbeitung → Claim** (`cleanup_params()` aus `collect()` oder aus dem Sweep `finish()`): Die Bearbeitungssperre
   ist gehalten, die Claim-Sperre wird **ohne Warten** versucht. Ist sie belegt, wird nichts gelöscht, die Entscheidung
   `deferred:claim-lock-busy` in der Historie festgehalten (einmal je Wechsel) und die Bearbeitung ans Ende der Reihe
   des Sweeps gestellt.
2. **Claim → Warteschlange** (`job_claim` → `execution_queue::take_turn()`): Wartezeit 5 s; ohne Sperre gilt der
   bisherige Halter.

Der Claim-Pfad (`job_claim`, `experiment_stop::close_sittings()`) nimmt **keine** Bearbeitungssperre, während er die
Claim-Sperre hält. Damit gibt es keinen Zyklus Bearbeitung ↔ Claim: Selbst wenn der umgekehrte Weg später hinzukäme,
könnte (1) wegen des try-locks nicht blockieren, sondern nur aufschieben.

## Warum die Claim-Sperre beim Entfernen der Personenparameter

Zwischen „keine andere offene Bearbeitung desselben Kontos in einem geteilten Kontext“ und dem Löschen darf keine
solche Bearbeitung ausgegeben werden. Ausgegeben wird nur unter der Claim-Sperre; wer sie hält, schließt das aus.
Geprüft in `host_reconciliation_test::test_the_cleanup_waits_for_what_may_still_need_the_parameters` (Claim-Sperre
belegt, offene Bearbeitung im geteilten Kontext, unbekannter Scope) und
`::test_deferred_cleanups_do_not_keep_the_others_waiting` (aufgeschobene Bearbeitungen verdrängen die übrigen nicht).

## Abschluss-Bits (`local_catquizlab_attempt.paramcleanup`)

| Bit | Konstante | Bedeutung, solange gesetzt |
|---|---|---|
| 1 | `FINALISE_PARAMS` | Personenparameter des Kontos in den Kontexten des Runs noch zu entfernen |
| 2 | `FINALISE_ARTEFACT` | Ende im Artefakt (`reasons.jsonl`) noch nicht dokumentiert |
| 4 | `FINALISE_HISTORY` | Terminale Historienzeile (COLLECTED) nach dem letzten STARTED noch nicht geschrieben |

`collect()` setzt mit der Trace 7 und löscht jedes Bit erst, wenn der Schritt nachweislich erledigt ist. Bricht der
Prozess dazwischen ab (Fault-Hooks `aftertrace`, `afterparams`, `afterartefact`, `beforedelete`), setzt der Sweep
(`resume_cleanup()`, eine Minute nach der letzten Änderung, älteste zuerst, je Bearbeitung unter ihrer Sperre) genau
die offenen Schritte fort: das Artefakt einmal (`artefact_store::document_once()`), die Historienzeile einmal. Geprüft in
`host_reconciliation_test::test_every_crash_point_after_the_trace_is_finished_once`.

`cli/param_cleanup.php` setzt für benannte Altbestände nur Bit 1 (`|= FINALISE_PARAMS`).
