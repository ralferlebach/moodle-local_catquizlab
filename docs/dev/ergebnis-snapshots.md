# Abschluss-Snapshots und Revisionen (#199)

Stand: Build 2026122500. Code: `classes/local/run_revision.php`, `classes/local/result_snapshots.php`,
`classes/local/live_revision.php`, `classes/local/results_query.php` (`pass_over()`), `classes/local/pass_aggregate.php`,
`classes/task/build_snapshots.php`, `classes/task/maintain_snapshots.php`, `classes/external/prepare_results.php`.

## Was gespeichert wird

| Art | Inhalt | Wann verwendet |
| --- | --- | --- |
| Block | Beobachtungen eines beendeten Laufs, wie sie die Ergebnisauswertung bildet | jede Auswahl, die den Lauf enthält; auch neben noch laufenden Läufen |
| Ansicht | ein Aggregat einer Auswahl, deren Läufe alle beendet sind | dieselbe Auswahl |
| Teil | Zwischenstand eines Aggregats über die beendeten Läufe einer Auswahl, die noch spielt | dieselbe Auswahl; die laufenden Läufe werden live dazugerechnet |
| Skalenergebnisse | gültige Skalenergebnisse je Sitzung eines beendeten Laufs, gepackt | Robustheit, solange ein anderer Lauf spielt oder eine andere Auswahl gefragt ist |
| Tatsachen | je beendetem Lauf und für sich: Kennzeichen von Pool, Skalen und Personen; Engine der Ausführungen; Sitzungen des Modusvergleichs mit dem Ergebnis ihrer Prüfung gegen das Orakel. Keine Antwort, kein Text | Modusvergleich, Statuszeile, Paarliste und Export mit CLASSIC-Referenz, auch neben laufenden Läufen |
| Vertrag | was die Sitzungen eines beendeten Laufs vom Parametervertrag zeigten | Laufseite, Forschungspaket |
| Fortschritt | Zahlen und Zeiten eines beendeten Experiments, als Karte (mit Läufen) und davon getrennt die wenigen Zahlen für die Gesamtsumme | Übersicht, eigene Seite, Live-Abfrage |

Nicht gespeichert werden HTML, Sitzungsdaten, Rechteentscheidungen und Rohspuren.

## Wann ein Eintrag gilt

Jeder Lauf hat einen Zähler (`local_catquizlab_revision`). Jede Änderung an Sitzungen, Spuren, Personen, Items,
Skalen, Status oder Manifest erhöht ihn in derselben Transaktion. Ein Eintrag nennt die Revision, aus der er entstand:
Zähler, CLASSIC-Referenz samt Quelle, Einstellungen, Versionen von Lab und Engine, Format. Ein Eintrag einer anderen
Revision wird nie ausgeliefert.

- **Bau:** nur im Hintergrund, nach dem Ende eines Experiments oder auf Anforderung der geöffneten Seite. Ein
  Seitenaufruf liest und schreibt nicht. Je Eintrag baut nur ein Prozess.
- **Überholter Bau:** Ändert sich die Revision während des Baus, wird das Ergebnis verworfen.
- **Revision der CLASSIC-Referenz:** umfasst alles, was der Vergleich liest: Experiment, Manifeste und Zähler der Läufe
  beider Seiten, die gespielte Engine, die Testeinstellungen der Engine sowie Anzahl und Summen von Items, Skalen und
  Personen. Grenze: Wer ein Personenprofil von Hand in der Datenbank ändert, ohne dass sich Länge oder Fähigkeitssumme
  ändern, wird erst beim nächsten Bau bemerkt. Kein Codeweg tut das.
- **Tatsachen je Lauf** gelten unter dem Zähler ihres eigenen Laufs. Ändert sich ein Lauf der Quelle, wird nur er neu
  gelesen. Die Kennzeichen von Pool, Skalen und Personen gelten, solange Anzahl, höchste ID und Summen der Zeilen gleich
  sind; sie gelten auch, während der Lauf noch spielt.
- **Zeitpunkt der Zahlen:** Alles, was ein Aufbau speichert, trägt dessen Beginn als Zeitpunkt. Alle Reiter nennen denselben,
  auch wenn der Aufbau länger dauert.
- **Zeiten im Fortschritt:** Gespeichert sind Zeitpunkte. Texte wie „Stand“, „Ende“ und „noch“ entstehen beim Lesen, zur Uhr
  des Aufrufs und in der Zeitzone der lesenden Person.
- **Eine Revision je Ausgabe:** Ändert sich ein beendeter Lauf, während eine Seite oder ein Export ihn liest, endet das
  Lesen mit `snapshot:changed` und beginnt einmal von vorn. CSV und JSON werden erst gesendet, wenn sie vollständig
  sind. Ausnahme ist die Schrittebene: Sie läuft direkt durch und endet bei einer Änderung mit der Zeile
  „UNVOLLSTÄNDIG“.
- **Beschädigter Block:** Die unbeschädigten Blöcke davor bleiben gültig; ab der letzten gelesenen Sitzung wird aus den
  Spuren weitergelesen, höchstens ein Block im Speicher. Vorher und nachher wird die Revision des Laufs geprüft.
- **Größe:** höchstens 256 MB; `admin/cli/cfg.php --component=local_catquizlab --name=snapshot_maxmb` ändert die Grenze. Was am längsten nicht gebraucht wurde, wird zuerst entfernt und bei Bedarf neu
  gebaut.
- **Löschen:** Purge und Löschen eines Experiments entfernen seine Einträge und Zähler.

## Wer rechnet

- **Große Auswahl:** Fehlen die Zahlen einer Auswahl mit mehr als 2000 Sitzungen, rechnet die Seite nicht selbst. Sie
  sagt, dass die Zahlen vorbereitet werden, zeigt keine einzige davon und fragt `local_catquizlab_prepare_results`.
  Genau eine Anfrage rechnet, die anderen warten auf ihre Sperre und lesen das Ergebnis. Dann lädt die Seite neu.
  Die Grenze ist `snapshot_direct` (`admin/cli/cfg.php --component=local_catquizlab --name=snapshot_direct`).
  Ohne JavaScript rechnet der Link „hier berechnen“ (`compute=1`) auf der Seite.
- **Kleine Auswahl:** wird beim Öffnen berechnet und danach im Hintergrund gespeichert.
- **Laufendes Experiment:** Beendete Läufe werden nicht noch einmal gelesen, weder ihre Spuren noch ihre Blöcke. Das gilt
  für Übersicht, Item-Nutzung, Exposition, Provenienz und Skalen. Die Reiter Robustheit und Modusvergleich werten alle
  Läufe gemeinsam aus (Paare über Läufe hinweg, Ränge) und lassen sich nicht aus Summen zusammensetzen. Der Modusvergleich
  rechnet aus den Tatsachen der beendeten Läufe und liest nur die laufenden live, mit und ohne CLASSIC-Referenz. Robustheit wird
  aus den Blöcken und den gespeicherten Skalenergebnissen neu gerechnet, ohne eine Spur der beendeten Läufe zu lesen.
  Diese Rechnung bleibt: bei 100 Läufen mit 50 000 Sitzungen gut 2 bis 3 Sekunden.
- **Abfragen je Lauf:** keine, auf keinem Reiter (`query_growth_test::test_no_tab_reads_run_by_run`; mit CLASSIC-Referenz
  `classic_reference_test::test_a_reference_costs_the_same_for_any_number_of_runs`). Ausnahme ist der
  Vergleich im Testverlauf: eine ganze Spur je gezeichneter Linie, weil die Linie aus ihr entsteht.
- **Übersicht aller Experimente:** Erst wird die Seite geschnitten, dann gelesen. Von jedem beendeten Experiment kommen
  die wenigen Zahlen der Gesamtsumme, eine Karte nur für die Experimente dieser Seite. Offene Experimente werden immer
  gelesen, weil die Gesamtprognose von ihnen abhängt.

## Neue Schreibstellen

Wer eine Tabelle ändert, aus der Ergebnisse entstehen, ruft in derselben Transaktion `run_revision::bump()` oder
`bump_attempts()` auf. `tests/result_snapshots_test.php` liest den Code und schlägt fehl, wenn eine Schreibstelle fehlt und
nicht mit Begründung ausgenommen ist.

## Nachladen

Gefaltete Teile holt `local_catquizlab_section` beim ersten Öffnen (`resultsbasis`, `experimentruns`, `workerlog`), mit
den Rechten und der Auswahl der Seite. Ohne JavaScript führt ein Link mit `full=1` zum selben Inhalt.

In der Analysebasis (`resultsbasis`) entstehen Populationssatz und Trichter erst beim Öffnen. Oben bleiben, was falsch oder
unvollständig ist: Populationsfehler, Design-Verluste, unvollständiges Design, Identitätswarnungen und die Basiszeile.

## Messen

- `profile=1` auf der Ergebnisseite (nur Administratoren): Phasen, Cache- und Snapshot-Treffer und je normalisierter
  Abfrage Aufrufe, Zeilen, Zeit und Tabellen, sofern die Datenbank Statistiken liefert. Keine Werte, keine Token.
- `cli/seed_reference.php`: zwei beendete Experimente, das zweite mit dem ersten als CLASSIC-Referenz, für diese Messung.
- `cli/bench_http.php`: jeder Aufruf mit Zeit, PHP-Spitze, Abfragen, gelesenen Zeilen, Bytes der Spuren und der Antwort,
  kalt und warm. „Zeilen gelesen“ kennt nur MariaDB, „Blockbytes“ nur PostgreSQL; beide sind keine Spurgröße.
