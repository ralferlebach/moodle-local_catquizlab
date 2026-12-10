# Abschlussvertrag, Execution-Identität und Recovery

Stand: CatQuizLab 0.7.92 (2026120102), Auftrag vom 01.12.2026 §3. Ursprünglich 0.7.85, Re-Audit 27.11.2026. Betrifft
#172–#177, #179, #181 AK06 und das P0-Issue „[ENGINE-LIFECYCLE]“.

## Execution-Identität und Fencing (#173)

Jeder Claim legt eine STARTED-Zeile in der Historie an. Ihre ID ist die Identität dieser Ausführung
(`local_catquizlab_attempt.executionid`, `local_catquizlab_attemptlog.executionid`). Sie ist eindeutig und wird nie
wiederverwendet. Das unterscheidet sie von `tries`: Ein Reset setzt `tries` zurück, auf CLARA Run 103 lautete die
Folge 2 → 3 → 2.

**Was die Identität trägt:**
- Der Worker bekommt sie mit dem Claim (`executionid`). Sie geht mit bind, heartbeat und report zurück
  (Worker-Contract 2) und steht im Request-Header `X-CatQuizLab-Attempt: sitting.try.executionid`.

**Wann ein Aufruf wirkt** (`lease_fence::check()`): Ein Aufruf wirkt nur, wenn die Bearbeitung unter ihrem Lock läuft,
derselbe Worker sie hält, die Execution-ID stimmt und die Lease nicht abgelaufen ist.

**Was mit allen anderen Aufrufen geschieht:** Fremde, ältere, abgelaufene und solche ohne Identität werden protokolliert
(`stale`) und nicht angewendet.

**Was nach einem abgewiesenen Report bleibt** (`recover_after_fenced_report()`): Das entscheidet der Server allein aus
seinem eigenen Zustand.
- **Abgelaufene Lease:** Die Bearbeitung wird zurückgegeben, wie es die Lease-Recovery auch tut.
- **Wieder in der Warteschlange, eigener Engine-Versuch complete:** Sie wird eingesammelt.
- **Idempotent:** Kommt derselbe Report noch einmal, ändert sich nichts.

## Abschlussvertrag (`completion_contract`)

**Wo er gilt:** Jeder Weg, der eine Bearbeitung beendet, endet im Collector. Der Collector fragt den Vertrag, bevor er
etwas speichert oder Personenparameter entfernt. Das gilt für:
- den Worker-Report,
- complete-before-start,
- den späten Report,
- die Reconciliation,
- die Lease-Recovery,
- TRACE_PENDING,
- das Resume.

**Was gespeichert wird:** Das Urteil steht in `completionjson` und in der Trace (`completion`). Es enthält:
- Host-Zustand, technischer Grund und Endcode,
- Form (geplant, gespielt, eindeutig, fremd, wiederholt, fehlend, unbeantwortet) und Trace,
- Klasse, Recovery,
- Quelle, Zeitpunkt, Regelversion.

| Klasse | Bedeutung | Recovery | In Auswertungen |
|---|---|---|---|
| regular | Design-Ende; bei fester Form die ganze Form, jedes Item einmal und beantwortet | none | ja, sofern die Gültigkeitsregeln es erlauben |
| incomplete | Ende vor dem, was das Design erlaubt (Form abgebrochen, Minimum nicht erreicht) | keep | nein (`completion_incomplete`) |
| technical | Zeitgrenze des Hosts, Engine-Fehler, von jemandem geschlossen | keep | nein (`completion_technical`) |
| unknown | nicht entscheidbar (kein bekannter Code, inkonsistente Form, Trace fehlt oder ist defekt) | decide | nein, nicht beurteilt (`completion_unknown`) |
| inprogress | Host-Versuch offen | continue | – |

**Ergänzende Regeln:**
- Ein Timeout ist nie ein Ergebnis, auch ohne Urteil und bei Bearbeitungen, die vor 0.7.85 eingesammelt wurden.
- Ein Zeitlimit ist nie Teil eines Lab-Designs, siehe `host-timeout.md`.
- Bearbeitungen ohne Urteil (vor 0.7.85) werden wie bisher nach den Gültigkeitsregeln beurteilt.

## Serverseitige Reconciliation abgeschlossener Hosts (0.7.92, Auftrag 01.12.2026 §3)

**Ausgangslage, CLARA Run 128 (30.11.2026):** Zehn Bearbeitungen standen auf FAILED. Alle hatten `tries` = 3 und keine
Trace. Ihre gebundenen Engine-Versuche waren auf dem Host abgeschlossen: neun durch die Zeitgrenze, einer mit „Keine
weiteren Fragen“.
- Kein Weg sah sie noch einmal an. Die Lease-Recovery sammelt nur bei abgelaufener Lease ein. `recover_traces` listet
  nur aufgegebene Traces. Ein Fehler-Report wurde wiederholt oder aufgegeben, egal was der Host hielt.
- Ihre Personenparameter blieben stehen und zählten auf Dauer für den Populations-Wächter.

**Regel (`host_reconciliation`):** Eingesammelt wird nur eine gebundene Bearbeitung, und nur wenn alles davon gilt:
- Der gebundene Versuch gehört dem Konto der Bearbeitung und der Aktivität des Runs.
- Er wurde durch keine Entscheidung ausgemustert (Generation).
- Er ist auf dem Host `complete`.
- Seine Question Usage ist die der Aktivität (Komponente `mod_adaptivequiz`, Modulkontext des Tests).
- Keine fremde Lease läuft.

Wie das Ende zählt, sagt der Abschlussvertrag wie bei jeder Sammlung. Ein reguläres Ende ist ein Ergebnis. Eine
Zeitgrenze ist ein technisches Ende: Es wird als Diagnose gesichert und ist nie ein Ergebnis (`result_validity`).
Personenparameter gehen erst, nachdem die Trace gespeichert ist. Nichts wird erneut gespielt, wieder eingereiht oder
gelöscht.

| Weg | Wann | Was |
|---|---|---|
| vor Retry/Abandon/Hold | `attempt_scheduler::apply_retry()`, `::hold()`, unter dem Lock der Bearbeitung | Hat der Host den gebundenen Versuch abgeschlossen, wird gesammelt statt wiederholt (`reconcile-before-retry`, `-abandon`, `-hold`). Auch `release_lease()` läuft dafür jetzt unter dem Lock. |
| Sweep | Pipeline-Tick, höchstens 25 je Tick | FAILED/QUEUED, gebunden, Host `complete`, geändert seit dem ersten Sweep (`reconcile_since`, beim ersten Lauf gesetzt). Ältere Bearbeitungen fasst er nie an. |
| CLI | `cli/reconcile_hosts.php` | Ohne `--apply` nur lesend: je Bearbeitung Host, Urteil (regulär, technisch, unvollständig), was geschähe, oder warum nichts. Mit `--apply --sittings=S:E,… --note="…"` nur die genannten Bearbeitungen mit dem freigegebenen Engine-Versuch. Ein geänderter Zustand wird abgelehnt; zweimal angewendet, ändert sich nichts. |

**Was nicht eingesammelt wird, mit Grund:**
- `not-bound`: Ein ungebundener Versuch ist bestenfalls der einzige des Kontos. Das reicht hier nicht.
- `engine-not-complete`: Der Host ist offen, der Resume-Weg gilt.
- `foreign-user`, `foreign-instance`, `engine-attempt-missing`.
- `quba-foreign-component`, `quba-foreign-context`, `quba-context-unknown`.
- `retired-engine-attempt`.
- `trace-given-up`: Das gehört zu `recover_traces.php --reopen`.
- `status:N`: läuft, ist eingesammelt oder abgebrochen.
- `leased`.

**Historie:** `hostreconciled` mit Weg, Notiz, Person und Server-Snapshot. Danach folgen, wie bei jeder Sammlung,
`hostclosed` (nur bei technischem Ende) und `collected` bzw. `tracepending`.

**Run 128 auf CLARA:**
1. Zuerst nur lesen: `php local/catquizlab/cli/reconcile_hosts.php --runid=128 --json`, Ausgabe sichern.
2. Angewendet wird nur nach Betreiberentscheidung, je Bearbeitung mit ihrem Engine-Versuch. Beispiel:
   `--apply --sittings=48453:31100 --note="…"`.

Erwartet wird, nicht garantiert:
- 48453 regulär, wenn der Vertrag die ganze Form bestätigt;
- die neun anderen technisch (`host_timeout`).

Die Personenparameter der zehn gehen erst nach gespeicherter Trace. Dann zählt sie der Wächter nicht mehr.

**Bekannte Grenze:** Bricht der Prozess zwischen gespeicherter Trace und dem Entfernen der Personenparameter ab, bleiben
die Parameter stehen. Die Bearbeitung ist dann eingesammelt, und kein Weg entfernt sie automatisch. Sichtbar ist das im
Wächter (`population_held`).

## Verwerfen und neu starten (#181 AK06, Entscheidung vom 30.11.2026)

Eine angehaltene oder endgültig fehlgeschlagene Bearbeitung lässt sich auf der Laufseite auf zwei Wegen weiterführen:
- **„Diese Bearbeitung erneut versuchen“:** setzt im selben Engine-Versuch fort.
- **„Verwerfen und neu starten“** (`sitting_recovery::discard_and_restart()`): Zuerst zeigt eine Seite, welche
  Engine-Versuche ausgemustert werden; erst nach Bestätigung geschieht etwas.
  - Die Versuche werden ausgemustert (`newgeneration`), nicht gelöscht.
  - Die Schätzwerte der Person in den Kontexten des Runs gehen (#174).
  - Die Bearbeitung wird mit `tries` = 0 und ohne Bindung wieder eingereiht; die nächste Ausführung beginnt einen neuen
    Versuch.
  - Das geht nur in einem Run, dessen Aktivität existiert und der nicht abgebrochen ist.

**Zustand des Experiments:** Ist nichts mehr zu spielen, aber Bearbeitungen sind angehalten oder endgültig
fehlgeschlagen, gilt:
- **„Unvollständig“** (`incomplete`), solange sich mindestens eine fortsetzen oder neu starten lässt. Nächster Schritt:
  „Fortsetzen oder neu starten“, mit Hinweis im Recovery-Bereich.
- **„Beendet, unvollständig“** (`finishedincomplete`, Phase `completefailures`), wenn keine davon mehr geht.

Nie „Abgeschlossen“. Bis 0.7.91 hieß ein solches Experiment im Fortschritt „Abgeschlossen“ und im Status
„Abgeschlossen, mit endgültig gescheiterten Bearbeitungen“. Waren nur angehaltene übrig, hieß es auch im Status
„Abgeschlossen“ (0.7.90 zählt sie getrennt von „failed“).

## Mehrdeutige Altbestände und Generationen

**Mehrdeutige Bearbeitungen:** Gemeint sind Bearbeitungen mit zwei oder mehr Engine-Versuchen der Person in der
Aktivität, von denen keiner gebunden ist.
- Es wird nichts automatisch ausgewählt: nicht nach ID, Datum, Zahl der Antworten oder `complete`.
- Beim Resume eines Experiments werden sie angehalten (`identity_mismatch`, `[identity:ambiguous-engine-attempt]`) und
  nicht wieder eingereiht.

**Entscheidungen** (`cli/sitting_recovery.php`): Ohne `--execute` liest das CLI nur. Jede Entscheidung wird in der
Historie festgehalten (`decided`), mit Begründung und Person, und ist idempotent. Bei einer laufenden Bearbeitung wird
nicht entschieden.

| Entscheidung | Wirkung |
|---|---|
| `--decision=bind --engineattemptid=N` | N ist der Versuch der Bearbeitung. Nur ein Versuch der Person in der Aktivität, nicht ausgemustert, und nur solange kein anderer gebunden ist. |
| `--decision=newgeneration` | Alle bisherigen Versuche werden ausgemustert (`local_catquizlab_retired`, mit Zustand und Zahl der Antworten zum Zeitpunkt). Die Bindung wird gelöst. Die nächste Ausführung beginnt einen neuen Versuch; die Vorgänger bleiben in der Engine. |
| `--decision=keep` | Das Ende bleibt, wie es ist; nichts wird erneut gespielt. |

Wieder eingereiht wird mit den üblichen Aktionen, etwa „Fehlgeschlagene erneut einreihen“.

## Historischer Audit (#174)

`cli/resume_integrity.php --runid=N [--json] [--mark]`, Regeln 2.

**Was er erfasst:** alle Bearbeitungen des Runs, unabhängig von `tries`, alle Engine-Versuche der Person und alle
Wiederaufnahmen in der Reihenfolge der Historie.

**Was er meldet:** Befunde je Bearbeitung, je Versuch und je Wiederaufnahme, jeweils mit Nenner.
- Was nicht belegbar ist, heißt `resume-unknown` oder `unknown`.
- Es gibt keine Kategorie „none“ und keine Entwarnung.

**Was `--mark` tut:** Es schreibt je Befund und Bearbeitung einmal eine Historienzeile (`audited`). Ergebnisse, Traces,
Status und Bindungen ändert es nicht.

## Zeitlimit des Hosts

Siehe `host-timeout.md`. Die Policy steht im Manifest (`hosttimelimit`). `cli/time_limits.php --runid=N` zeigt die
Fristen offener Versuche. Der Pipeline-Tick warnt im Run-Log (`time_limit_near`).

## Zustände in der Bearbeitungsliste (#175 AK05)

Die Liste der Bearbeitungen eines Runs (`runs.php`, Spalte Status, `data-state`) nennt den Zustand so, wie er für die
Recovery zählt (`attempt_scheduler::state_in_words()`, EN/DE). Der Status allein sagt in mehreren Fällen nur
„fehlgeschlagen“ oder „eingesammelt“.

| Zustand | Wann | Was zu tun ist |
|---|---|---|
| `held` – angehalten | Letztes Wort der Historie ist `held` (verletzte Invariante), oder `lasterror` beginnt mit `[identity:` | Ursache beheben, dann wieder einreihen oder mit `sitting_recovery` entscheiden |
| `exhausted` – endgültig fehlgeschlagen | fehlgeschlagen, Wiederholungen aufgebraucht, nicht angehalten | wieder einreihen, wenn ein neuer Versuch sinnvoll ist |
| `decided` – entschieden | letztes Wort ist eine Entscheidung (`decided`) | wieder einreihen, um wie entschieden zu spielen |
| `technical` / `incomplete` / `unknown` | eingesammelt, Abschlussvertrag nicht regulär | Diagnose, kein Ergebnis; siehe unten |
| sonst | Status wie bisher (wartet, läuft, eingesammelt, …) | – |

## Recovery-Leitfaden

1. **Bearbeitung angehalten mit `identity_mismatch`:**
   - Mit `cli/sitting_recovery.php --attemptid=N` die Kandidaten ansehen.
   - Dann binden, wenn der richtige Versuch belegbar ist, oder eine neue Generation starten.
   - Anschließend erneut einreihen.
2. **Abschluss `technical/host_timeout`:**
   - Die Trace ist Diagnose und kein Ergebnis.
   - Soll die Bearbeitung neu gespielt werden: `newgeneration`, dann erneut einreihen. Sonst `keep`.
3. **Abschluss `unknown`:** Vor einer Entscheidung die Historie und den Engine-Versuch prüfen. Das Urteil nennt den
   Grund (`why`).
4. **Run 103 auf CLARA:**
   - Zuerst nur lesen: `cli/resume_integrity.php --runid=103 --json` und sichern.
   - Markieren, binden oder neu generieren nur nach fachlicher Entscheidung.
   - Kein Reset und kein Löschen.

## Seit 0.7.93: Crash-Fenster geschlossen (Abschlussauftrag vom 01.12.2026, §3.1)

- **Sweep fair:** höchstens 25 je Tick ab einem Cursor (`reconcile_cursor`), am Ende wieder von vorn. Nicht Sammelbares
  wird mit Grund übersprungen (`skipped`) und verdrängt nichts mehr.
- **Historischer Schutz:** Der Sweep nimmt nur Bearbeitungen mit einer Id über `reconcile_since_id`, der höchsten Id beim
  Scharfschalten. Ältere Bearbeitungen werden nur über `cli/reconcile_hosts.php` angefasst, und nur benannte.
- **Crash nach der Trace:** `paramcleanup` = 1 wird mit der Trace geschrieben und erst nach dem Entfernen der
  Personenparameter auf 0 gesetzt. Der Sweep setzt ein liegengebliebenes Entfernen nach einer Minute fort, unter dem
  Lock der Bearbeitung. Er wartet, solange eine andere Bearbeitung desselben Kontos läuft. Altbestand vor 0.7.93 listet
  `cli/param_cleanup.php` nur lesend; entfernt wird nur für benannte Bearbeitungen und mit Notiz.
- **Schreiben nur nach erneuter Prüfung:** Status, Bindung, Ausmusterung und Identität werden unter dem Lock unmittelbar
  vor dem Schreiben noch einmal bestätigt. `hostreconciled` wird nach der Sammlung geschrieben, mit ihrem Ergebnis.
- **Host nicht lesbar vor einer Wiederholung:** Die Bearbeitung wird angehalten (`reconcile_unknown`), nicht erneut
  gespielt.
- **„Verwerfen und neu starten“:**
  - Die gezeigten Engine-Versuche werden unter dem Lock erneut bestätigt (`changed-since-shown`).
  - Ein offener Host-Versuch wird über `mod_adaptivequiz` `resume_actions::restart()` beendet (Host-Lock, Stopcode
    `restarted`), bevor er ausgemustert wird.
  - Bricht der Vorgang zwischen beidem ab, sammelt die Reconciliation den Versuch nicht ein (`host-restarted`); ein
    erneutes Verwerfen schließt die Entscheidung ab.
- **Prüfbar mit:**
  - `host_reconciliation_test`: Starvation mit 25 + 50 Bearbeitungen, Arming-Race, Crash nach der Trace (Fault-Hook
    `attempt_collector::simulate('aftertrace')`), Host nicht lesbar (`host_reconciliation::simulate('assess')`),
    reiner Trockenlauf, Ergebnis-Pipeline mit 1 regulären und 9 technischen Enden.
  - Verwerfen mit offenem Host-Versuch.

## Wechselwirkung mit der globalen Steuerung (#194, #175, seit 0.8.1)

Pause und Stopp der gesamten Ausführung ändern keinen Abschluss: gesammelte Bearbeitungen bleiben COLLECTED vor dem
Aufräumen der Personenparameter, fortsetzbare Bearbeitungen werden beim Stopp nur unterbrochen (QUEUED, ihr
Engine-Versuch bleibt), nichts wird CANCELLED oder gelöscht. Recovery-Aktionen, die etwas zerstören oder neu
provisionieren (Reset, Breaker-Freigabe, Verwerfen und Neustart), werden während eines globalen Halts abgelehnt; sie
sind nach dem Fortsetzen wie zuvor verfügbar. Einzelheiten: `docs/dev/globale-steuerung.md`.
