# Langlauf in Segmenten (R2-P0-3, #172 DoD02, seit 0.7.94)

Zwanzig klassische Bearbeitungen mit je 2502 Items brauchen auf einem GitHub-Runner länger als die 360 Minuten, die
ein Job laufen darf. `acceptance.yml` spielt sie deshalb in bis zu drei Jobs nacheinander (`long-run-twenty-1/2/3`), je
Engine-Linie (Moodle 4.5 mit PostgreSQL 16, Moodle 5.3 mit PostgreSQL 17). Ein Segment setzt genau dort fort, wo das
vorige aufgehört hat: dieselbe Datenbank, dasselbe moodledata, dasselbe Experiment.

## Ablauf je Segment

1. **Was bleibt zu tun:** Liegt `state/done` vor, ist der Lauf in einem früheren Segment fertig geworden; das Segment
   reicht das nur weiter. Fehlt im Segment 2 oder 3 der Zustand des vorigen (`state/experimentid`), ist das ein Fehler.
2. **Site:** `acceptance-setup.sh` richtet Moodle frisch ein; ab Segment 2 wird danach der Stand des vorigen Segments
   eingespielt: Webserver und PHP-FPM gestoppt, `pg_restore --clean --if-exists` des Dumps im PostgreSQL-Container
   (`docker exec`), moodledata ersetzt (ohne Caches, Sessions, Temp, Locks), Dienste gestartet, Caches geleert.
3. **Spielen:** Segment 1 legt das Experiment mit `cli/smoke.php --prepare-only` an (20 Personen, Pool 2500,
   mindestens 2502 Antworten). Danach `cli/long_run_segment.php --experimentid --minutes --concurrency=20`, ab Segment 2
   mit `--resume`: Es setzt das Experiment über den normalen Fortsetzungsweg fort (`experiment_resume`), startet die
   Worker und spielt, bis alles gesammelt ist oder die Minuten um sind. Dann stoppt es das Experiment über den
   regulären Stopp (`experiment_stop`) und wartet, bis kein Worker mehr spielt. Die Zusammenfassung (`segment-N.json`)
   sagt, ob alles fertig ist (`done`). Ist beim Fortsetzen nichts mehr offen und jede Bearbeitung gesammelt, ist das
   Segment fertig (kein Fehler); jede andere Ablehnung des Fortsetzens ist ein Fehler.
4. **Fertig:** `cli/long_run_check.php --answers=2502 --allow-transient` prüft jede Bearbeitung: gesammelt; die Trace
   enthält so viele Antworten wie verlangt; ihr Engine-Versuch ist der gebundene, vollständig und der einzige ihres
   Kontos auf der Aktivität; jede weitere Ausführung setzte diesen Versuch beim Zählerstand der Engine fort; keine
   Ausführung scheiterte außer an transienten Gründen; die Personenparameter sind nach dem Sammeln weg. Dazu kommen
   der Lebenszyklus-Export und der Request-Report.
5. **Nicht fertig:** `pg_dump -Fc` und moodledata als Artefakt `long-run-twenty-state-<Linie>-<N>` (7 Tage) für das
   nächste Segment.

Jeder Job lädt seinen Release-Manifest-Eintrag und seine Nachweise hoch. Ein Download des vorigen Zustands, der
fehlschlägt, bricht das Segment nicht stillschweigend ab: Schritt 1 meldet ihn als Fehler.

## Versuchszähler

Seit 0.7.99 kostet eine Ausführung, die der Stopp am Segmentende beendet, keinen der drei Versuche
(`attempt_scheduler::stopped_executions()`, `tests/retry_ceiling_test.php`). Die Ausführungsnummer zählt weiter. Offen
ist eine Betreiberentscheidung (#172, A): ob das nur für nachweislich saubere Übergaben gelten soll (Lease gültig, Worker
lebt). Heute gilt es auch, wenn der Worker beim Stopp schon tot war.

## Was dabei gilt

- Unterbrochen wird nur über den regulären Stopp. Eine Bearbeitung, die gerade gespielt wird, endet mit ihrer Lease
  und wird beim Fortsetzen wie jede fortsetzbare Bearbeitung wieder aufgenommen (#172, #173): derselbe Engine-Versuch,
  die gespeicherten Antworten als Basis.
- Kein Neustart einer Bearbeitung ohne ausdrückliche Entscheidung; kein Abschneiden bei 1000.
- Grenzen: Ein Segment-Wechsel ist selbst ein Wiederaufnahmefall und gehört damit zum Prüfgegenstand. Die
  Gesamtlaufzeit über alle Segmente ist keine Durchsatzaussage (zwei Setups dazwischen).

## D1-Segmente: Spielzeit bis zur Frist, Checkpoint vor den Berichten (Build 2026121702)

Alle acht Segment-1-Jobs des D1-Laufs 49918437499 endeten rot in „Play segment 1“; die Folgejobs fanden keinen
Checkpoint. Im selben 330-Minuten-Schritt lagen die Vorbereitung des Pools (Segment 1) bzw. die Wiederherstellung
(Segmente 2–4), 290 Minuten Spiel, die Berichte über 290 Minuten Engine-Tracing und erst danach der Checkpoint, ohne
Zeitreserve. `d1-segment.sh` spielt jetzt bis zur Frist des Schritts (`STEP_DEADLINE`, Standard Start + 330 min) abzüglich
`POST_MIN` (45 min) und schreibt den Checkpoint vor den Berichten. Der Workflow lädt den Zustand hoch, sobald
`checkpoint.json` oder `done.json` vorliegt, auch wenn ein späterer Bericht scheitert (der Job bleibt dann rot, die Zelle
wird nicht neu gespielt). Weniger als 20 Minuten Restspielzeit nach der Vorbereitung beenden das Segment sofort rot.
Die Ursache ist aus der Schrittarithmetik abgeleitet; die Segment-1-Logs des Laufs (Artefakte
`d1-*-2500-w{20,30}-seg1`) bestätigen sie oder widerlegen sie.

## Korrektur der Ursache und Planer (Build 2026121703)

Die acht roten Segment-1-Jobs des Laufs 49918437499 endeten nach Auditor-Lesung der Joblogs nicht am Zeitlimit, sondern
mit `AttributeError: 'str' object has no attribute 'get'`: die Matrixzeile iterierte die Sitzungs-Maps der
Segmentzusammenfassung als Listen. `d1_segment_row.py` liest jetzt die Zähler des Produzenten und prüft sie gegen die
Maps (Selbsttest im Gate und in der Moodle-CI). Der Zustand wird nur hochgeladen, wenn dieses Segment ihn selbst
geschrieben (`checkpoint=written`, `done=true`) oder eine fertige Zelle weitergereicht hat. Der Planer paart
`pgsql:labbase:625:30` mit dem akzeptierten Release-Bein aus 49918437499 (gleicher Engine-Satz, gleiches Messdesign).

## Vergleich mit dem akzeptierten Referenzbein, Segmentvertrag (Build 2026121800)

- **Referenzbein:** Paart der Planer ein geplantes Bein mit einem akzeptierten Bein eines früheren Laufs, nennt er die
  Referenz vollständig (Lauf, Artefakt-ID und -Name, Schritt, Commit, Release-Engine-Satz, Design, Sammelseiten). Der
  Vergleichsjob lädt das Artefakt per ID aus seinem Lauf (`actions: read`); `d1_compare.py` prüft es unabhängig
  (Manifest, Pins und Design des Checkouts, Telemetrie und Matrixzeile, Request-Zahl der Roh-CSV gegen Report und
  Zeile, SHA-256 jeder Datei) und vergleicht erst dann. Fehlend, verändert oder inkompatibel ist eine Lücke. Die
  Sammelseiten (`job_complete`, `sitting_state`, `sitting_bind`) haben sich nach dem Referenz-Commit geändert und
  stehen getrennt als Vorher/Nachher der Commits.
- **Offline-Regression:** `test_d1_reference.py` (Plan → Vergleich über die Kommandozeilen) und
  `test_d1_segment_contract.py` (`d1-segment.sh` gegen Attrappen: frischer Checkpoint vor den Reports, Reportfehler
  danach rot mit Checkpoint, terminaler Reportfehler ohne Endbeleg, kein Fortschritt kein Checkpoint, zu wenig Zeit
  kein Spiel).
- **Budget POST_MIN:** In den acht Segment-1-Läufen von 49918437499 lagen zwischen Spielende und Manifest 29–52 s,
  alle drei Reports eingeschlossen. Die Dauer des Checkpoints (Dump, Tar) ist noch nicht gemessen; `seg*-phases.jsonl`
  misst sie im nächsten Lauf. POST_MIN bleibt 45.
