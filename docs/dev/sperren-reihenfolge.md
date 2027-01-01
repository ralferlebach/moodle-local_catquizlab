# Sperren und ihre Reihenfolge (R2-P0-2, seit 0.7.94)

Alle Sperren laufen über Moodles Lock-Factory (`\core\lock\lock_config::get_lock_factory()`). Stand: Quelltext 0.8.0, Build 2026120901 (Registrierung seit Build 2026120900, zuvor 2026120802),
erhoben mit `grep -rn "sitting_lock::run\|get_lock_factory(" classes cli`.

## Die Sperren

| Factory / Ressource | Wer | Wartezeit |
|---|---|---|
| `local_catquizlab_attempt` / `attempt<id>` (`sitting_lock`) | bind, oracle_answer, job_complete, collect, host_reconciliation, attempt_scheduler (Reclaim, Reset, Reopen), sitting_recovery, Sweep `resume_cleanup`, `cli/param_cleanup.php` | 0 bzw. `COLLECT_WAIT`; `cli/param_cleanup.php` 5 s |
| `local_catquizlab_claim` / `claim` | `job_claim` | `LOCK_TIMEOUT` |
| `local_catquizlab_claim` / `claim` | `experiment_stop` | 10 s; seit 0.8.1 (#194) ohne Lock **nichts** – Antwort `busy`, kein Lauf und keine Bearbeitung verändert |
| `local_catquizlab_globalop` / `op<id>` | Ausführung eines globalen Vorgangs (`global_control::carry_out()`): die Anfrage (0 s, belegt → `busy`) oder der Task `global_operation` (5 s, belegt → Moodle-Retry) | 0 s / 5 s |
| Zeile `config_plugins` `local_catquizlab/globalcontrol` (Zaun, DB-Zeilensperre) | jede bindende Annahme (`global_control::admit()`: `FOR SHARE` / `LOCK IN SHARE MODE`) und jeder Moduswechsel (`FOR UPDATE`), immer in der Transaktion, die annimmt bzw. wechselt | Sperrwartezeit der Datenbank |
| `local_catquizlab_claim` / `claim` | `worker_registry::register()` (aus `acquire_slot()` und `adopt_generation()`), jede Registrierung seit 2026120900 (#184): Lesen von Identität, Slot und den gehaltenen Ausführungen, Schreiben der Generation samt Zulassung | `REGISTER_LOCK_WAIT` = 10 s; belegt → keine Registrierung (`worker_refused`, `claim-lock-busy`), der Worker fragt erneut |
| `local_catquizlab_claim` / `claim` | `attempt_collector::cleanup_params()` | **0 s (try-lock)**; belegt → `deferred:claim-lock-busy` |
| `local_catquizlab_queue` / `advance` | `execution_queue::take_turn()` (aus dem Claim), Tick, `take_front()`; seit 0.7.98 auch das Einreihen (`enqueue()`, P01: kein eigener `enqueue`-Lock mehr; ohne Lock `busy`, nichts geschrieben) | 5 s, 10 s bzw. 30 s |
| `local_catquizlab_loadguard` / … | Kapazität (evaluate 0 s, release 10 s, drain 5 s) | — |
| `local_catquizlab_setup` / `run_<id>` | Setup-Task `orchestrate_run` (0 s, belegt → Moodle-Retry), `run_lifecycle::reset()` (10 s), Aggregation `aggregate_results` (10 s, belegt → Moodle-Retry) — seit 0.7.98 eine Sperre für Setup, Reset und Aggregation eines Laufs (P03/P05) | 0 s / 10 s |
| `local_catquizlab_continue` / `e<id>` | `experiment_continue::continue()` von der Seite (10 s), `continue_work()` der Task (0 s, belegt → Moodle-Retry) | 10 s / 0 s |
| `local_catquizlab_resume` / `e<id>` | `experiment_resume::resume()` (10 s), `resume_work()` der Task (0 s) | 10 s / 0 s |
| `local_catquizlab_delete` / `e<id>` | Lösch-Task `delete_experiment` (0 s, belegt → Moodle-Retry) | 0 s |
| `local_catquizlab_prepare` / `experiment<id>` | `prepare_experiment` (0 s, belegt → `preparebusy`, Moodle-Retry) | 0 s |
| `local_catquizlab_runs` / `e<id>` | Anlegen der Soll-Läufe (`create_sweep`, `create_missing_runs`) | 10 s |
| `local_catquizlab_launch` / `plan` | Worker-Planung (`worker_launcher`) | 10 s |
| `local_catquizlab_hygiene` / `decisions` | Entscheidungen der Engine-Hygiene (`engine_hygiene::record_decisions()`) | 30 s |
| `local_catquizlab_section` / `course<id>` | Abschnitt eines Experiments anlegen (`experiment_container::provision()`, 30 s) und Aktivität eines Laufs anlegen (`test_provisioner::add_activity()`, 60 s, seit 2026123000); belegt → Wiederholung der Einrichtung. Innerhalb der Setup-Sperre, darunter keine weitere Sperre des Plugins | 30 s / 60 s |
| `local_catquizlab_replay` / `replay` | Diagnose eines Workers (`attempt_replay::run()`, seit 2027010101): eine zugleich auf der ganzen Website; belegt → `busy`. Immer die äußerste Sperre, darunter höchstens die der Bearbeitung | `WAIT` = 10 s |
| `local_catquizlab_metadata` | Metadaten | — |

## Reihenfolge

Verschachtelt werden nur diese Paare:

1. **Bearbeitung → Claim** (`cleanup_params()` aus `collect()` oder aus dem Sweep `finish()`): Die Bearbeitungssperre
   ist gehalten, die Claim-Sperre wird **ohne Warten** versucht. Ist sie belegt, wird nichts gelöscht, die Entscheidung
   `deferred:claim-lock-busy` in der Historie festgehalten (einmal je Wechsel) und die Bearbeitung ans Ende der Reihe
   des Sweeps gestellt.
2. **Claim → Warteschlange** (`job_claim` → `execution_queue::take_turn()`): Wartezeit 5 s; ohne Sperre gilt der
   bisherige Halter.

Seit 0.7.98 außerdem, immer von außen nach innen:

3. **Continue → Warteschlange** (`continue()` → `enqueue()`): Die Absicht wird unter beiden Sperren in einer Transaktion
   geschrieben. Ein Lauf der Queue nimmt nie die Continue-Sperre.
4. **Continue → Setup** (`rebuild_setup()` → `run_lifecycle::reset()`) und **Continue → Resume**
   (`continue_runs()` → `experiment_resume::resume()`): Setup und Resume nehmen keine Continue-Sperre.
5. **Setup-Sperre allein:** Setup, Reset und Aggregation eines Laufs schließen einander aus. Keiner von ihnen nimmt
   danach die Queue- oder Claim-Sperre; die Übergabe an die Queue (`advance_now()`) folgt nach der Freigabe.

6. **Registrierung → (keine)** (seit 0.8.0, #184; seit 2026120900 jede Registrierung und Adoption): Unter der Claim-Sperre
   werden Identität, Slot und – bei einer Adoption – ein lebender Halter neu gelesen, die genaue Menge der Ausführungen
   des Prozesses davor festgehalten (`attempt_scheduler::held_leases()`) und die neue Generation mit der Zulassung
   geschrieben; darunter keine andere Sperre. Freigegeben werden nach der Freigabe der Claim-Sperre genau diese
   Ausführungen, je Bearbeitung unter deren Sperre und nur solange dieselbe Ausführung sie hält
   (`release_held()`). Ein Claim des neuen Prozesses – auch in derselben Sekunde – ist nie darunter (bis 0.8.0 galt
   „gestartet nicht nach der Sekunde der Registrierung“).
7. **Worker-Planung → Claim** (`worker_launcher` unter `launch`/`plan` → `acquire_slot()`): Die Claim-Sperre wird mit
   `REGISTER_LOCK_WAIT` versucht. Kein Pfad unter der Claim-Sperre nimmt die Planungssperre, also kein Zyklus.

8. **… → Zaun** (seit 0.8.1, #194): Die Zeilensperre des Zauns ist immer die **innerste**. Sie wird in der Transaktion
   genommen, die etwas annimmt (Einreihen unter der Queue-Sperre, Claim und Registrierung unter der Claim-Sperre,
   Setup-Stufe, Laufstart) oder den Modus wechselt, und mit deren Commit freigegeben. Unter ihr wird keine weitere
   Sperre genommen und keine lange Arbeit getan. Annahmen teilen sich die Sperre (kein Engpass: Annahmen warten nicht
   aufeinander); ein Moduswechsel wartet, bis laufende Annahmen committet sind, und jede danach gesendete Annahme
   wartet auf den Commit des Wechsels und sieht ihn. Belegt durch `tests/fence_race_test.php` mit zwei echten
   Prozessen auf PostgreSQL und MariaDB. Die Vorgangssperre `op<id>` liegt außen: der Stopp nimmt unter ihr je
   Bearbeitung deren Sperre (Unterbrechung per CAS auf die genaue Ausführung) und den Zaun nur in seinem ersten Commit.

9. **Setup → Kapazitätsanteil → Kurssperre → Zeilen** (seit 2026123100, #217/#218/#219): Der Anteil
   (`local_catquizlab_budget`, `share<n>`) wird nach der Laufsperre genommen und nie gewartet; ohne Anteil endet die Aufgabe
   und wird später wieder gefragt. Die Zuteilung selbst steht kurz unter `admission`; darunter keine andere Sperre. Die
   Kurssperre wird in jedem Schritt nur per bedingtem `UPDATE` gewechselt, die Änderung läuft unter `local_catquizlab_section`.
   Eine Kettenzeile (`local_catquizlab_chain`) wird vor den Zeilen der Versuche gesperrt, der Zaun bleibt innen. Übersicht:
   [kurssperre-kapazitaet-pakete.md](kurssperre-kapazitaet-pakete.md).

Lange Arbeit (Setup, Löschen, Aggregation) läuft nie unter der Queue- oder der Claim-Sperre.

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
