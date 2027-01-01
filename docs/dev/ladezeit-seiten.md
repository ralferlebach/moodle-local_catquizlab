# Ladezeit der Einstellungsseite: Ursachen und Behebung

[English](ladezeit-seiten.en.md)

Befund vom 29.12.2026: Die Seite mit der Zahl der Worker (`index.php?tab=settings`) lud auf einer Website mit vielen
Experimenten sehr langsam. Behoben mit Build 2026122900.

## Ursachen

| Nr. | Was die Seite tat | Wo | Betrifft |
|---|---|---|---|
| 1 | Sie las die Bearbeitungen für jedes Experiment der Warteschlange einzeln, obwohl eine Abfrage für alle reicht. | `db_readiness::plan_for()` | Einstellungen, globaler Stopp, Sammelstart |
| 2 | Sie suchte zu jeder offenen Bearbeitung mit Engine-Versuch in der ganzen Tabelle nach einer zweiten mit demselben Versuch. Die Spalte `engineattemptid` hatte keinen Index. | `db_readiness::plan()` | wie 1, dazu die Vorschau vor einem Start und die Fortschrittsansicht |
| 3 | Fehlten die Pakete oder der Browser des Workers, fragte sie zwei Download-Server ab, bis zu 10 s je Server und mehrmals je Aufruf. Eine reine Ansicht merkte sich die Antwort nicht. | `worker_runtime::reachable()` | jede Seite des Plugins |
| 4 | Die Zählung der Warteschlange gruppierte über das ganze Manifest jedes Runs. | `attempt_scheduler::queue_breakdown()` | jede Seite mit dem gemeinsamen Kopf, Live-Abfrage |
| 5 | Moodle baute für das Menü jeder Administrationsseite alle Einstellungen des Plugins auf und prüfte dabei den Zugang des Workers. | `settings.php` | alle Administrationsseiten |

1 und 2 sind die Hauptursache. Die Kosten wuchsen mit Experimenten × Bearbeitungen und mit begonnenen × allen Bearbeitungen. Auf
PostgreSQL überwog 1, auf MariaDB 2. Das Formular selbst war nie langsam: Die Zeit fiel für die Prüfung darunter an, ob die Datenbank
für die eingestellten Worker reicht.

## Behebung

1. Der Plan aller Experimente wird einmal gelesen (`reads()`), dann je Experiment berechnet (`plan_from()`). Die Zählung kommt allein
   aus dem Index über Run und Status.
2. Doppelt gebundene Engine-Versuche werden in einer Abfrage für genau die betroffenen Versuche gesucht. Der neue Index
   `engineattemptid` entsteht beim Upgrade.
3. Nur die Seite „Vorbereitung“ fragt die Download-Server, höchstens 3 s je Server, und merkt sich die Antwort 10 Minuten im Cache.
   Alle anderen Seiten zeigen die letzte Antwort oder „Noch nicht geprüft“. Einrichtung und Kommandozeile prüfen wie bisher.
4. Erst wird je Run gezählt, dann kommt das Manifest dazu.
5. Die Einstellungen werden nur aufgebaut, wo Moodle sie zeigt, durchsucht oder speichert (`$ADMIN->fulltree`).

Die Ergebnisse sind unverändert: 80 Vergleiche der alten mit der neuen Berechnung auf zufälligen Zuordnungen (eigene, fremde, doppelte,
fehlende Engine-Versuche), 40 je Datenbank, ohne Abweichung.

## Messung

Ganze Seite über HTTP, zweiter bis vierter Aufruf, Testserver:

| Fall | vorher | nachher |
|---|---:|---:|
| Einstellungen, PostgreSQL: 40 Experimente in der Warteschlange, 135.400 Bearbeitungen, 50 begonnen | 10,0–10,2 s | 0,42–0,45 s |
| Einstellungen, MariaDB: 13 Experimente, 67.630 Bearbeitungen, 50 begonnen | 5,3–5,4 s | 0,42–0,44 s |
| Vorbereitung, PostgreSQL | 0,88–0,95 s | 0,43–0,46 s |
| Vorbereitung, MariaDB | 1,6–1,7 s | 0,52–0,59 s |

Browser fehlt, und die Firewall antwortet nicht; leere Warteschlange, zweiter Aufruf:

| Seite | vorher | nachher |
|---|---:|---:|
| Einstellungen | 16,8 s | 0,37 s |
| Vorbereitung | 41,5 s | 0,57 s (erster Aufruf 2,7 s) |

Mit 200 statt 50 begonnenen Bearbeitungen brauchte allein der Plan vorher 16–17 s.

## Was das festhält

- `db_readiness_test::test_the_plan_of_the_line_is_read_once`: Zahl der Abfragen, gleiche Ergebnisse, Index vorhanden
- `request_readonly_test::test_only_the_preparation_page_asks_the_network` und
  `test_an_unknown_answer_is_not_a_failure_of_the_network`
- `capacity_settings_callback_test::test_the_settings_are_built_only_where_they_are_shown`
