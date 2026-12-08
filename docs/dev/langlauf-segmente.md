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

## Was dabei gilt

- Unterbrochen wird nur über den regulären Stopp. Eine Bearbeitung, die gerade gespielt wird, endet mit ihrer Lease
  und wird beim Fortsetzen wie jede fortsetzbare Bearbeitung wieder aufgenommen (#172, #173): derselbe Engine-Versuch,
  die gespeicherten Antworten als Basis.
- Kein Neustart einer Bearbeitung ohne ausdrückliche Entscheidung; kein Abschneiden bei 1000.
- Grenzen: Ein Segment-Wechsel ist selbst ein Wiederaufnahmefall und gehört damit zum Prüfgegenstand. Die
  Gesamtlaufzeit über alle Segmente ist keine Durchsatzaussage (zwei Setups dazwischen).
