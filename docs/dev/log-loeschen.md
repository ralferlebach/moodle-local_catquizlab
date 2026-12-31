# Log-Einträge der Simulation löschen

Simulierte Personen und die Worker hinterlassen in Moodles Logs ebenso viele Einträge wie echter Betrieb. Die Seite „Log-Einträge der Simulation löschen“ (`logcleanup.php`) löscht davon die Einträge vor einem gewählten Zeitpunkt. Zu erreichen ist sie über **Einstellungen → Log-Einträge löschen …**, dort, wo auch die Zahl der Worker eingestellt wird. Nötig ist das Recht `moodle/site:config`, weil Moodles Log der ganzen Website gehört.

## Ablauf

1. Datum und Uhrzeit wählen und ankreuzen, welche Arten von Einträgen gelöscht werden sollen.
2. **Einträge zählen** zeigt je Art, wie viele es sind. Bis hierhin wird nichts geändert.
3. **… Einträge endgültig löschen** beauftragt den Hintergrund. Gelöschte Einträge lassen sich nicht wiederherstellen.

Automatisch wird nie gelöscht.

## Was gelöscht wird und was bleibt

| Art | Tabelle | Welche Einträge |
|---|---|---|
| Aktionen simulierter Personen | `logstore_standard_log` | Konten mit der Adresse `@catlab.invalid`, auch bereits gelöschte |
| Anfragen der Worker | `logstore_standard_log` | Aufrufe der Webservice-Funktionen dieses Plugins |
| Einrichten und Löschen von Runs | `logstore_standard_log` | Hintergrundarbeiten im Experimentkurs |
| Bewertungsverlauf simulierter Personen | `grade_grades_history` | dieselben Konten |
| Ausgaben der Hintergrundaufgaben | `task_log` | nur `component = local_catquizlab` |
| Debug-Log dieses Plugins | `local_catquizlab_debug` | alle |

Einträge echter Personen bleiben. Ebenso bleiben der Verlauf der Testbearbeitungen und Runs, Entscheidungen, Exporte und Löschungen, denn darauf beruhen die Ergebnisse.

## Verhalten im Betrieb

- Gelöscht wird in Paketen von höchstens 20 000 Einträgen oder 5 Sekunden, jedes in einer eigenen Transaktion. Bricht ein Paket ab, wird es mit seinem Merker zurückgenommen und wiederholt.
- Die Arbeit nimmt einen Anteil des gemeinsamen Hintergrundkontingents ([Kurssperre, Kapazität und Pakete](kurssperre-kapazitaet-pakete.md)). Experimente laufen weiter.
- Der Fortschritt steht auf der Seite und unter „Laufende Vorgänge“. Eine spätere Löschung löst eine noch laufende ab.
- Was nach der Bestätigung geschrieben wird, ist nie betroffen.

## Speicherplatz

Nach dem Löschen behält die Datenbank den Platz und nutzt ihn wieder. Kleiner werden die Dateien erst durch `VACUUM (FULL, ANALYZE)` (PostgreSQL) oder `OPTIMIZE TABLE` (MariaDB, MySQL). Die Seite zeigt Größe, freien Anteil und den fertigen Befehl. Ausgeführt wird er dort nicht, weil er die Tabelle sperrt.

## Prüfungen

`tests/log_cleanup_test.php`: was geht und was bleibt, jede Art einzeln, Pakete und ein erzwungener Fehler, abgelehnte Eingaben, Befehl je Datenbank. `tests/playwright/logcleanup.spec.js`: zählen, ansehen, erst nach der Bestätigung löschen; fremdes Konto und fehlender Sitzungsschlüssel werden abgewiesen.
