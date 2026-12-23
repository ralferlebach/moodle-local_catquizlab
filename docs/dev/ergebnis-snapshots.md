# Abschluss-Snapshots und Revisionen (#199)

Stand: Build 2026122301. Code: `classes/local/run_revision.php`, `classes/local/result_snapshots.php`,
`classes/local/live_revision.php`, `classes/task/build_snapshots.php`, `classes/task/maintain_snapshots.php`.

## Was gespeichert wird

| Art | Inhalt | Wann verwendet |
| --- | --- | --- |
| Block | Beobachtungen eines beendeten Laufs, wie sie die Ergebnisauswertung bildet | jede Auswahl, die den Lauf enthält; auch neben noch laufenden Läufen |
| Ansicht | ein Aggregat einer Auswahl, deren Läufe alle beendet sind | dieselbe Auswahl |
| Fortschritt | Zahlen und Zeiten eines beendeten Experiments | Übersicht, eigene Seite, Live-Abfrage |

Nicht gespeichert werden HTML, Sitzungsdaten, Rechteentscheidungen und Rohspuren.

## Wann ein Eintrag gilt

Jeder Lauf hat einen Zähler (`local_catquizlab_revision`). Jede Änderung an Sitzungen, Spuren, Personen, Items,
Skalen, Status oder Manifest erhöht ihn in derselben Transaktion. Ein Eintrag nennt die Revision, aus der er entstand:
Zähler, CLASSIC-Referenz samt Quelle, Einstellungen, Versionen von Lab und Engine, Format. Ein Eintrag einer anderen
Revision wird nie ausgeliefert.

- **Bau:** nur im Hintergrund, nach dem Ende eines Experiments oder auf Anforderung der geöffneten Seite. Ein
  Seitenaufruf liest und schreibt nicht. Je Eintrag baut nur ein Prozess.
- **Überholter Bau:** Ändert sich die Revision während des Baus, wird das Ergebnis verworfen.
- **Größe:** höchstens 256 MB; `admin/cli/cfg.php --component=local_catquizlab --name=snapshot_maxmb` ändert die Grenze. Was am längsten nicht gebraucht wurde, wird zuerst entfernt und bei Bedarf neu
  gebaut.
- **Löschen:** Purge und Löschen eines Experiments entfernen seine Einträge und Zähler.

## Neue Schreibstellen

Wer eine Tabelle ändert, aus der Ergebnisse entstehen, ruft in derselben Transaktion `run_revision::bump()` oder
`bump_attempts()` auf. `tests/result_snapshots_test.php` liest den Code und schlägt fehl, wenn eine Schreibstelle fehlt und
nicht mit Begründung ausgenommen ist.

## Nachladen

Gefaltete Teile holt `local_catquizlab_section` beim ersten Öffnen (`resultsbasis`, `experimentruns`, `workerlog`), mit
den Rechten und der Auswahl der Seite. Ohne JavaScript führt ein Link mit `full=1` zum selben Inhalt.
