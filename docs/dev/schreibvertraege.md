# Schreibzugriffe auf Moodle und die CAT-Engine (#209)

[English](schreibvertraege.en.md)

Das Plugin benutzt Moodles Funktionen, wo es eine passende gibt: Konten anlegen und löschen, Einschreibungen, Rollen, Kurse, Abschnitte, Aktivitäten, Fragen, Webservices, Sitzungen, Dateien. Dieses Dokument nennt **jeden** Fall, in dem es stattdessen direkt in eine fremde Tabelle schreibt, und warum.

Die Liste ist verbindlich: `tests/foreign_writes_test.php` liest den Programmcode und schlägt fehl, wenn eine Stelle dazukommt oder wegfällt.

## Tabellen von Moodle

| Tabelle | Wo | Was | Warum keine Moodle-Funktion | Cache, Ereignis, Transaktion |
|---|---|---|---|---|
| `user` | `simulated_account::open`, `::close` | Passwort und Sperre **simulierter** Konten, erkannt an `@catlab.invalid` | `user_update_user()` prüft und schreibt alle Felder und löst je Aufruf ein Ereignis aus; hier geschieht es je Testbearbeitung zweimal, hunderttausendfach | bedingtes UPDATE gegen gleichzeitige Prozesse; Sitzungen beendet Moodles Session-Manager; kein Ereignis, weil keine Person betroffen ist |
| `user` | `db/uninstall.php`, `db/upgrade.php` | alle simulierten Konten sperren | zehntausende auf einmal | ein UPDATE; Sitzungen über den Session-Manager |
| `external_tokens` | `db/upgrade.php` | den eigenen Dienstschlüssel ersetzen | es gibt keine Funktion zum Erneuern an derselben Stelle | Transaktion mit der eigenen Einstellung |
| `question_categories` | `experiment_container::question_category`, `core_compat::top_question_category` | Kategorie je Experiment unter der obersten Kategorie des Kurses | Moodles Klasse dafür ist eine Formularklasse, die sich zwischen 4.5 und 5.x unterscheidet und umleitet | oberste Kategorie bis Moodle 4.5 über `question_get_top_category()`; ab 5.0 bedient die Funktion nur noch Aktivitäten, dort sucht oder legt `core_compat::top_question_category()` sie an; kein Cache |
| `question_bank_entries` | `materialiser::set_idnumber`, `::flush_idnumbers` | ID-Nummer einer selbst erzeugten Frage | `save_question()` erzeugte dafür eine zweite Version der Frage | je Frage vorher auf Eindeutigkeit geprüft |
| `question_usages` | `purger::delete_engine_objects` | leere Nutzungen eigener Versuche | Moodles Löschfunktion lässt sie auf MySQL und MariaDB stehen (innerer Join) | nur nachweislich eigene und leere |
| `adaptivequiz_attempt` | `engine_dryrun::first_question` | Probeversuch, um die erste Frage zu prüfen | die Aktivität legt Versuche nur in einer Browsersitzung an | Transaktion, immer zurückgerollt |
| `task_adhoc` | `runs.php`, `purger`, `work_budget::wake` | eigene Aufgabe sofort wiederholen, eigene Aufgaben eines gelöschten Laufs entfernen, eine wartende eigene Aufgabe vorziehen, sobald ein Arbeitsanteil frei ist | Moodle bietet dafür keine Funktion | nur `component = local_catquizlab`; Moodle liest die Tabelle ohne Cache |
| `task_scheduled` | `db/upgrade.php` | Zeitplan einer eigenen Aufgabe in einem alten Upgrade-Schritt | beim Upgrade üblich | – |
| `config_plugins` | `global_control` | eigene Einstellung `globalcontrol` unter Zeilensperre | `set_config()` kann nicht vergleichen und setzen; zwei gleichzeitige Bedienungen würden sich überschreiben | danach verwirft es Moodles Konfigurations-Cache |
| `logstore_standard_log`, `grade_grades_history`, `task_log` | `log_cleanup` | Einträge **der Simulation** vor einem gewählten Zeitpunkt löschen, nur auf Anforderung und nach einer Vorschau | Moodles eigene Aufräumaufgaben löschen nur alles, was älter ist, nicht das einer Simulation | in Paketen mit je einer Transaktion; Einträge echter Personen bleiben ([Log-Einträge löschen](log-loeschen.md)) |
| `files` | `provider::forget_one` | Konto aus eigenen Dateien entfernen (Datenschutzanfrage) | `stored_file` kann das nicht | nur eigene Komponente |

## Tabellen der Engine (`local_catquiz`)

Die Engine bietet für Skalen, Kontexte, Item- und Personenparameter keine öffentliche Schnittstelle, die ohne Datei-Upload oder Formular auskommt. Das Plugin schreibt die Zeilen, die auch ihr eigener Import schreibt.

| Tabelle | Wo | Was |
|---|---|---|
| `local_catquiz_catcontext`, `_catscales` | `scale_provisioner` | je Lauf ein Kontext und ein eigener Skalenbaum |
| `local_catquiz_items`, `_itemparams` | `cat_item_provisioner` | Zuordnung und Parameter der erzeugten Items |
| `local_catquiz_personparams` | `user_provisioner` | Startfähigkeit einer simulierten Person; nach der Messung entfernt |
| alle fünf | `purger`, `scale_inventory`, `user_provisioner` | Löschen, nur über gespeicherte IDs des Laufs |

**Regeln für diese Schreibzugriffe**

- **Eigentum:** Geschrieben und gelöscht wird nur, was das Plugin selbst angelegt hat und worauf die Tabellen `scalemap`, `item` und `person` eines Laufs zeigen. Vor und nach einer vollständigen Löschung zählt `engine_footprint` nach.
- **Vertrag:** Geschrieben wird gegen die festgelegten Stände in `.github/engine-pins*.env`. `engine_policy` und `cat_readiness` prüfen vor einem Lauf, ob die Engine lesen kann, was geschrieben wurde.
- **Caches der Engine:** Skalen und Kontexte sind neu, wenn sie geschrieben werden; es gibt keinen alten Stand. Personenparameter liest die Engine je Versuch aus der Datenbank.
- **Unberührt:** Berechnung, Schätzverfahren, Priors, Abbruchregeln. Das Plugin ändert keinen Code und keine Einstellung der Engine.
- **Rückfall:** Ändert die Engine ihr Schema, bricht die Einrichtung eines Laufs mit einer Meldung ab. Vorhandene Ergebnisse bleiben lesbar, weil Traces im eigenen Bestand liegen.

## Was mit #209 geändert wurde

Auf Moodles Funktionen umgestellt, mit Cache und Ereignis: Kurs sichtbar machen (`course_change_visibility()`), Abschnitt anlegen und benennen (`course_create_section()`, `course_update_section()`), Dienst einschalten und Konto freischalten (`webservice`), technisches Konto ändern (`user_update_user()`), Schlüssel löschen (`webservice::delete_user_ws_tokens()`). Fragenkategorien liegen immer unter der obersten Kategorie; vorher konnte in einem Kurs ohne Fragen eine zweite oberste entstehen.
