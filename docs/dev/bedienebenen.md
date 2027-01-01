# Ebenen, Aktionen und Diagnose

Die Seite „Durchführung & Fortschritt“ zeigt vier Ebenen: alle Experimente, ein Experiment, einen seiner Läufe, einen Versuch. Jede Ebene hat ihre eigene Zeile mit eigenen Aktionen. Eine Aktion reicht nie weiter als die Zeile, in der sie steht, und ihre Beschriftung nennt, was sie erreicht.

## Die Ebenen

| Ebene | Adresse | Erste Schaltfläche, je nach Zustand | Anhalten | Diagnose und Protokoll |
|---|---|---|---|---|
| Alle Experimente | `runs.php` | Warteschlange fortsetzen, wenn sie pausiert oder gestoppt ist | Pause, Alles stoppen … | ganze Installation |
| Experiment | `runs.php?experimentid=…` | Starten, Fortsetzen, Wiederaufnehmen oder Ergebnisse | Experiment stoppen … | dieses Experiment |
| Lauf | `runs.php?runid=…` | Starten, Pause beenden, Wiederaufnehmen oder Ergebnisse | Pause und Lauf abbrechen … (getrennt) | dieser Lauf |
| Versuch | `runs.php?runid=…&attemptid=…` | – | Versuch stoppen … | dieser Versuch: Verlauf, Antworten, Artefakte |

- Die dunkle Systemleiste betrifft immer die ganze Installation. Ein gewähltes Experiment, ein Lauf oder ein Filter ändert daran nichts.
- **„Fortsetzen“ in der Systemleiste gibt nur die Warteschlange frei.** Es startet keine geplanten Experimente. Mehrere Experimente werden nur gemeinsam gestartet, wenn man sie unter „Planen“ auswählt.
- Hinter „Mehr“ stehen selten gebrauchte Aktionen. Der Rückweg steht über jeder Ebene. Filter, Seite, aufgeklappte Teile, Fokus und Scrollposition bleiben erhalten.
- Was gerade nicht geht, wird nicht angeboten. Wo jemand danach sucht, steht der Grund.

## Laufende Vorgänge (#220)

Direkt unter der Auswahl steht, was gerade arbeitet: zuerst das gewählte Experiment, darunter die übrige Installation, höchstens zwölf Zeilen. Der Rest wird gezählt.

| Angabe | Bedeutung |
|---|---|
| Zustand | Angenommen, Einrichtung, Läuft, Auswertung, Wartet, Pause, Stopp in Arbeit, Keine Rückmeldung, Fehler, Abgeschlossen |
| Menge | „… von …“ mit Einheit. Ist die Gesamtzahl nicht bekannt, steht nur die erledigte Menge da, kein Prozentwert. |
| Versuche | regulär, technische Diagnosen, endgültig fehlgeschlagen, angehalten, gestoppt, unvollständig: jede Zahl für sich |
| Letztes Zeichen | Uhrzeit der letzten bestätigten Arbeit. Nach 5 Minuten ohne Zeichen steht dort „Keine Rückmeldung“. |
| Grund und Nächstes | worauf gewartet wird und wer als Nächstes prüft |
| Voraussichtliches Ende | nur mit tragfähiger Grundlage, sonst mit Begründung |

Die Anzeige nutzt die vorhandene Abfrage der Seite. Unverändertes wird nicht erneut gesendet. Antworten zu einer früheren Auswahl werden verworfen. Fällt die Verbindung aus, bleibt der letzte Stand mit seiner Uhrzeit stehen, bis man die Aktualisierung fortsetzt. Wer das Experiment nicht sehen darf, bekommt keine Daten.

Gemessen am 31.12.2026 auf einem Rechner mit 4 Kernen, eine Antwort auf die Abfrage der Fortschrittsseite:

| Läufe | Fall | Lesezugriffe PostgreSQL / MariaDB | Dauer in ms | Antwort in Byte |
|---|---|---|---|---|
| 1 | kalt | 168 / 137 | 334 / 377 | 9.638 |
| 1 | Stand bekannt | 21 / 21 | 10 / 8 | 1.285 |
| 100 | kalt | 140 / 112 | 351 / 236 | 339.910 |
| 100 | Stand bekannt | 21 / 21 | 15 / 12 | 10.656 |
| 100 | nur die Übersicht | 11 / 11 | 13 / 8 | – |

Die Zahl der Lesezugriffe wächst nicht mit der Zahl der Läufe.

## Diagnose und Reparatur

`diagnosis.php` liest nur und ändert nie etwas. Zu jeder möglichen Reparatur stehen dort: wen sie betrifft, die Ursache, was geschieht, was bleibt und was ausgenommen ist. Erst die Schaltfläche darunter führt sie aus.

Die Schaltfläche schickt den Zustand mit, für den sie angezeigt wurde. Hat er sich inzwischen geändert, wird nichts ausgeführt; die Seite zeigt die Vorschau neu. Ein Link oder Lesezeichen auf eine frühere Reparaturadresse öffnet dieselbe Vorschau.

## Einen Versuch stoppen

„Versuch stoppen …“ hält nur den gewählten Versuch an und behält Antworten, Verlauf und Platz. Ein wartender Versuch ist sofort gestoppt. Ein Versuch in Bearbeitung erhält die Nachricht und hält bei der nächsten Frage an. Niemand gibt ihn wieder aus, bis er mit „Diesen Versuch erneut anstellen“ zurückgegeben wird. Die übrigen Versuche des Laufs gehen weiter.

## Alle Aktionen

Fehlt eine Aktion in dieser Liste, schlägt der Test fehl. Für jede versucht [`actions_matrix.spec.js`](../../tests/playwright/actions_matrix.spec.js) den falschen Weg: ohne Sitzungsschlüssel, mit einem falschen, über einen Link, ohne Bestätigung und als jemand ohne das Recht, auch mit genau dem Formular, das ausgeführt würde. Nach jedem Versuch werden Tabellen, Aufgaben und Einstellungen des Plugins mit dem Stand davor verglichen. Die letzte Spalte sagt, was der richtige Weg geändert hat, oder nennt den Test, der ihn spielt.

| Aktion | Reichweite | Ort | Ausführung | Recht | Richtiger Weg, geprüft |
|---|---|---|---|---|---|
| `runs.php` · `globalresume` | ganze Installation | direkt | erst Vorschau | `operateglobal` | runs.php: globalop, task_adhoc, settings |
| `runs.php` · `globalpause` | ganze Installation | direkt | sofort | `operateglobal` | runs.php: globalop, settings |
| `runs.php` · `globalstop` | ganze Installation | direkt | erst Vorschau | `operateglobal` | runs.php: attempt, attemptlog, globalop, task_adhoc, settings |
| `operations.php` · `killpipeline` | ganze Installation | Betrieb & Einstellungen oder Vorbereitung | erst Vorschau | `operateglobal` | runs.php: globalop, task_adhoc, settings |
| `runs.php` · `resetallheld` | ganze Installation | Diagnose & Reparatur | erst Vorschau | `execute` | diagnosis.php: chain, runlog, task_adhoc |
| `runs.php` · `goonchain` (neu) | ganze Installation | Betrieb & Einstellungen oder Vorbereitung | sofort | `execute` | `live_overview_test.php` |
| `operations.php` · `wizard` | ganze Installation | Betrieb & Einstellungen oder Vorbereitung | sofort | `execute` | `playwright/experiment.spec.js` |
| `operations.php` · `wizardstart` | ganze Installation | Betrieb & Einstellungen oder Vorbereitung | sofort | `execute` | `playwright/experiment.spec.js` |
| `operations.php` · `setupruntime` | ganze Installation | Betrieb & Einstellungen oder Vorbereitung | sofort | `execute` | `runtime_installer_test.php` |
| `operations.php` · `setupaccess` | ganze Installation | Betrieb & Einstellungen oder Vorbereitung | sofort | `execute` | nur Antwort |
| `operations.php` · `installbrowser` | ganze Installation | Betrieb & Einstellungen oder Vorbereitung | sofort | `execute` | `runtime_installer_test.php` |
| `operations.php` · `setphpcli` | ganze Installation | Betrieb & Einstellungen oder Vorbereitung | sofort | `config` | nur Antwort |
| `operations.php` · `selftest` | ganze Installation | Betrieb & Einstellungen oder Vorbereitung | sofort | `execute` | `selftest_probe_test.php` |
| `operations.php` · `dbrefresh` (neu) | ganze Installation | Betrieb & Einstellungen oder Vorbereitung | liest nur | `execute` | nur Antwort |
| `operations.php` · `startworkers` | ganze Installation | Betrieb & Einstellungen oder Vorbereitung | sofort | `execute` | `worker_start_feedback_test.php` |
| `operations.php` · `reap` | ganze Installation | Diagnose & Reparatur | erst Vorschau | `execute` | `repair_plan_test.php` |
| `operations.php` · `releaseorphans` | ganze Installation | Diagnose & Reparatur | erst Vorschau | `execute` | `repair_plan_test.php` |
| `operations.php` · `releaseguard` | ganze Installation | Betrieb & Einstellungen oder Vorbereitung | sofort | `config` | `loadguard_release_test.php` |
| `operations.php` · `killtasks` | ganze Installation | Betrieb & Einstellungen oder Vorbereitung | sofort | `operateglobal` | runs.php: nur Antwort |
| `operations.php` · `killworkers` | ganze Installation | Betrieb & Einstellungen oder Vorbereitung | sofort | `operateglobal` | worker |
| `operations.php` · `purgeempty` | ganze Installation | nirgends, abgelehnt | sofort | `execute` | für alle abgelehnt |
| `operations.php` · `exportdebug` | ganze Installation | Betrieb & Einstellungen oder Vorbereitung | liest nur | `debug` | eine Datei, nichts geändert |
| `operations.php` · `cleardebug` | ganze Installation | Betrieb & Einstellungen oder Vorbereitung | sofort | `debug` | nur Antwort |
| `tasks.php` · `runscheduled` | ganze Installation | Betrieb & Einstellungen oder Vorbereitung | sofort | `execute` | runs.php: runlog, execqueue, task_adhoc, settings |
| `runs.php` · `requeuetask` | ganze Installation | Betrieb & Einstellungen oder Vorbereitung | sofort | `execute` | nur Antwort |
| `experiment.php` · `createsweep` | Experiment | Planen | sofort | `execute` | experiment.php?id=…: experiment, run |
| `experiment.php` · `createsweepandstart` | Experiment | Planen | sofort | `execute` | experiment.php?id=…: experiment, run, runlog, task_adhoc |
| `experiment.php` · `startdrafts` | Experiment | Planen | sofort | `execute` | experiment, run, runlog, task_adhoc |
| `runs.php` · `prepareexperiment` | Experiment | „Mehr“ | sofort | `execute` | `playwright/experiment.spec.js` |
| `runs.php` · `startruns` | Experiment | „Mehr“ | sofort | `execute` | runs.php?experimentid=…: experiment, run, runlog, task_adhoc |
| `runs.php` · `startexperiment` | Experiment | erste Schaltfläche der Zeile | sofort | `execute` | runs.php?experimentid=…: execqueue |
| `runs.php` · `stopexperiment` | Experiment | direkt | erst Vorschau | `execute` | runs.php?experimentid=…: experiment, run, attempt, runlog, execqueue, attemptlog |
| `runs.php` · `resumeexperiment` | Experiment | erste Schaltfläche der Zeile | erst Vorschau | `execute` | `playwright/experiments_resume.spec.js` |
| `runs.php` · `continueexperiment` | Experiment | erste Schaltfläche der Zeile | erst Vorschau | `execute` | `playwright/experiments_continue.spec.js` |
| `runs.php` · `restartstopped` | Experiment | „Mehr“ | erst Vorschau | `execute` | `playwright/experiments_resume.spec.js` |
| `experiment.php` · `duplicate` | Experiment | Planen | sofort | `edit` | index.php?tab=experiments&q=: experiment |
| `experiment.php` · `export` | Experiment | Planen | liest nur | `export` | eine Datei, nichts geändert |
| `experiment.php` · `archive` | Experiment | Planen | sofort | `edit` | index.php?tab=experiments&q=: experiment |
| `experiment.php` · `delete` | Experiment | Planen | erst Vorschau | `purge` | `behat/experiment_workflow.feature` |
| `import.php` · `storearchive` | Experiment | Planen | erst Vorschau | `edit` | `behat/import_batch.feature` |
| `presets.php` · `extract` | Experiment | Planen | sofort | `edit` | preset |
| `presets.php` · `delete` | Experiment | Planen | sofort | `edit` | `preset_library_test.php` |
| `runs.php` · `provision` | Lauf | erste Schaltfläche der Zeile | sofort | `execute` | `experiment_continue_test.php` |
| `runs.php` · `recheck` | Lauf | erste Schaltfläche der Zeile | sofort | `execute` | `experiment_continue_test.php` |
| `runs.php` · `start` | Lauf | erste Schaltfläche der Zeile | sofort | `execute` | runs.php?runid=…: experiment, run, runlog, task_adhoc |
| `operations.php` · `pauserun` | Lauf | direkt | sofort | `execute` | runs.php?runid=…: run, runlog |
| `operations.php` · `resumerun` | Lauf | erste Schaltfläche der Zeile | sofort | `execute` | runs.php?runid=…: run, runlog |
| `runs.php` · `resumerun` | Lauf | erste Schaltfläche der Zeile | erst Vorschau | `execute` | `experiment_resume_test.php` |
| `runs.php` · `cancel` | Lauf | direkt | erst Vorschau | `execute` | diagnosis.php: run, attempt, runlog, attemptlog |
| `runs.php` · `resetcircuit` | Lauf | Diagnose & Reparatur | erst Vorschau | `execute` | `run_recovery_test.php` |
| `runs.php` · `repairaccess` | Lauf | Diagnose & Reparatur | erst Vorschau | `execute` | `access_readiness_test.php` |
| `runs.php` · `cleanscales` | Lauf | Diagnose & Reparatur | erst Vorschau | `purge` | `scale_inventory_test.php` |
| `runs.php` · `requeuefailed` | Lauf | Diagnose & Reparatur | erst Vorschau | `execute` | diagnosis.php: run, attempt, runlog, attemptlog |
| `runs.php` · `requeueincomplete` | Lauf | Diagnose & Reparatur | erst Vorschau | `execute` | diagnosis.php: run, attempt, runlog, attemptlog |
| `runs.php` · `reset` | Lauf | „Mehr“ | erst Vorschau | `execute` | diagnosis.php: experiment, run, person, attempt, runlog, attemptlog |
| `runs.php` · `resetrerun` | Lauf | „Mehr“ | erst Vorschau | `execute` | runs.php?runid=…: run, person, attempt, runlog, attemptlog, task_adhoc |
| `runs.php` · `reproduce` | Lauf | „Mehr“ | sofort | `execute` | runs.php?runid=…: run |
| `runs.php` · `delete` | Lauf | „Mehr“ | erst Vorschau | `purge` | runs.php?runid=…: run, attempt, runlog, attemptlog, task_adhoc |
| `runs.php` · `deletedeep` | Lauf | „Mehr“ | erst Vorschau | `purge` | runs.php?runid=…: run, attempt, runlog, attemptlog |
| `runs.php` · `queueexport` | Lauf | „Mehr“ | sofort | `export` | runs.php?runid=…: task_adhoc |
| `runs.php` · `artefactzip` | Lauf | „Mehr“ | liest nur | `debug` | `playwright/downloads.spec.js` |
| `runs.php` · `requeueattempt` | Versuch | Diagnose & Reparatur | erst Vorschau | `execute` | diagnosis.php: attempt, attemptlog, task_adhoc |
| `runs.php` · `restartattempt` | Versuch | Diagnose & Reparatur | erst Vorschau | `execute` | `playwright/restart_changed.spec.js` |
| `runs.php` · `stopattempt` (neu) | Versuch | Diagnose & Reparatur | erst Vorschau | `execute` | diagnosis.php: attempt, attemptlog |
| `results.php` · `package` | Ergebnisse | Ergebnisse | liest nur | `view` | eine Datei, nichts geändert |
| `results.php` · `researchpackage` | Ergebnisse | Ergebnisse | liest nur | `export` | eine Datei, nichts geändert |
| `results.php` · `researchpackagelater` | Ergebnisse | Ergebnisse | sofort | `export` | task_adhoc |
| `results.php` · `csv` | Ergebnisse | Ergebnisse | liest nur | `export` | eine Datei, nichts geändert |
| `results.php` · `json` | Ergebnisse | Ergebnisse | liest nur | `export` | eine Datei, nichts geändert |
| `results.php` · `meta` | Ergebnisse | Ergebnisse | liest nur | `export` | eine Datei, nichts geändert |
| `compare.php` · `export` | Ergebnisse | Ergebnisse | liest nur | `export` | eine Datei, nichts geändert |
| `classicref.php` · `assign` | Ergebnisse | Ergebnisse | sofort | `edit` | `classic_reference_test.php` |
| `classicref.php` · `revoke` | Ergebnisse | Ergebnisse | sofort | `edit` | `classic_reference_test.php` |
| `classicref.php` · `export` | Ergebnisse | Ergebnisse | liest nur | `export` | eine Datei, nichts geändert |

## Vor und nach dem Umbau

Beide Stände wurden mit derselben Kopie einer Datenbank gelesen, als Administrator, als jemand mit Leserecht und als jemand mit Ausführungsrecht: davor je 32 Seiten, alle Bedienelemente mit Ziel und Formularwerten. Der Vergleich danach:

- Jede Aktion von vorher ist am selben Objekt erreichbar: direkt, hinter „Mehr“, in der Diagnose oder unter „Betrieb & Einstellungen“.
- „Alle unvollständigen Versuche erneut anstellen“ wird nur angeboten, wo es solche Versuche gibt. Vorher stand die Schaltfläche auch ohne Wirkung da.
- „Fehler zurücksetzen und fortsetzen“ wird nicht für einen Lauf angeboten, dessen Einrichtung nie fertig wurde. Die Diagnose sagt das und führt zu „Experiment weiterführen“, das ihn zuerst einrichtet.
- „Neu lesen“ der Datenbank-Befunde ist eine Schaltfläche statt eines Links, weil dabei gemessen wird.
- Wer nur lesen darf, sieht keine Schaltflächen mehr, die abgelehnt würden.
- Keine Rolle hat ein Recht hinzugewonnen. `purgeempty` bleibt abgelehnt.
