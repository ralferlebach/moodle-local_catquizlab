# Nachmessung: Testbearbeitungen ohne Ergebnis neu beginnen (#215)

Eine Testbearbeitung kann enden, ohne dass sie ein Ergebnis hat: Alle Versuche sind aufgebraucht, das Zeitlimit der
Testaktivität hat sie geschlossen, oder die Engine hat einen Fehler gemeldet. Die Seite „Ab der ersten Frage neu messen“
(`remeasure.php`) stellt solche Fälle nach Auswahl und Bestätigung wieder in die Warteschlange.

Zu erreichen ist sie vom Fortschritt eines Experiments, aus der Diagnose eines Runs (auch je Zeile) und aus dem Hinweis zur
Wiederherstellung.

## Was wählbar ist

| Ende | Wählbar | Warum |
|---|---|---|
| endgültig fehlgeschlagen | ja | kein Ergebnis, keine Wiederholung mehr übrig |
| eingesammelt, technisch beendet durch Zeitlimit oder Enginefehler | ja | zählt nicht als Ergebnis |
| regulär | nie | ist das Ergebnis |
| zurückgehalten, von einer Person entschieden, unvollständig, von jemandem geschlossen, unklar | nein, getrennt gezählt | braucht zuerst eine Entscheidung |
| laufend, wartend, Spur steht noch aus, abgebrochen | nein | noch nicht vorbei oder bewusst beendet |

„Erneut versuchen“ und „Fortsetzen“ sind etwas anderes: Sie machen dort weiter, wo die Bearbeitung stehen geblieben ist.

## Was im Weg stehen kann

Neu gemessen wird nur unter nachweislich denselben Bedingungen. Die Vorschau nennt für jeden Fall das Hindernis:
Experiment wird gelöscht, Run abgebrochen oder angehalten, Testaktivität fehlt, Einrichtung unvollständig, Seeds fehlen,
Engine-Version geändert oder nicht belegt, Regeln der Engine geändert oder nicht belegt, Testeinstellungen weichen ab,
Aufgabenpool unvollständig oder verändert, Konto nicht mehr das simulierte, Profil fehlt, mehrere Bindungen an die Engine,
Nacharbeiten offen, schon freigegeben, schon dreimal neu gemessen.

## Ablauf

1. Die Vorschau liest nur. Sie zählt jeden Fall einmal und bildet über die geeigneten einen Fingerabdruck aus Zustand,
   Ausführung, Engine-Versuch und Zahl der bisherigen Messungen.
2. Die Bestätigung verlangt eine Begründung, `POST`, den Sitzungsschlüssel und das Recht `execute`. Unter einer Sperre je
   Experiment wird die Vorschau wiederholt; weicht der Fingerabdruck ab, geschieht nichts.
3. Freigaben und Hintergrundarbeit (`mass_chain`, Phase `remeasure`, 25 je Paket) werden gemeinsam gespeichert. Das erste
   Paket läuft sofort.
4. Je Fall, unter der Sperre der Bearbeitung und in einer Transaktion: erneut prüfen, bisherigen Stand nach
   `local_catquizlab_remeasure` übernehmen, Engine-Versuch stilllegen, Schätzwerte der Person im Kontext des Runs löschen,
   in die Warteschlange stellen, Run öffnen. Hat sich etwas geändert, wird die Freigabe mit Grund abgelehnt.

Eine doppelt gesendete Bestätigung ändert nichts. Bricht ein Prozess ab, macht das nächste Paket an derselben Stelle weiter.
Pause und Stopp halten die Arbeit an, die Freigaben bleiben. Das Experiment stellt sich in der Ausführungsreihe hinten an und
verdrängt kein laufendes. Ein Run gilt erst als beendet, wenn keine Freigabe mehr offen ist.

## Gleiche Antworten

Die Antwort einer simulierten Person auf eine Aufgabe hängt nur von Seed, Zwilling (Schema 2) oder Person (Schema 1) und
Aufgabe ab. Eine Aufgabe, die in beiden Messungen vorkommt, wird deshalb gleich beantwortet, auch bei Teilpunkten. Welche
Aufgaben ein adaptiver Test stellt, kann abweichen. Die Exporte zeigen beides: `commonitems`, `sameanswers` und
`itemsequence` (`same`, `prefix`, `different`).

## Neues Konto, dieselbe Person

Die Engine merkt sich je Moodle-Konto, welche Aufgaben es gesehen hat, und wertet diese in der Voreinstellung zehn Tage lang ab
(`lasttimeplayedpenalty`). Mit demselben Konto mied eine adaptive Nachmessung deshalb genau die Aufgaben der ersten: Im echten
Durchlauf vom 31.12.2026 hatten beide Messungen keine einzige gemeinsam. Sie wäre ein anderer Test gewesen als der, den sie ersetzt.

Jede neue Generation einer Bearbeitung bekommt darum ein neues simuliertes Konto, bei der Nachmessung wie bei „Verwerfen und neu
starten“. Person, Zwilling, Fähigkeit, Profil und Seeds bleiben, und nur von ihnen hängen die Antworten ab. Das frühere Konto
bleibt gesperrt, behält seine Versuche und wird mit dem Run gelöscht. Danach stimmte im selben Durchlauf die Folge der ersten
fünf Aufgaben samt Antworten überein (`prefix`).

## Auswertung

Je Platz im Design zählt höchstens eine Messung, der Nenner bleibt gleich. Der Export je Bearbeitung hat die Spalten
`remeasurements`, `originalend` und `itemsequence`; die Ebene `remeasurement` und die Tabelle `remeasurements` des
Forschungsdatenpakets stellen frühere und neue Messung nebeneinander. Gespeicherte Exporte und Snapshots ändern sich nicht;
neue Abfragen rechnen neu, weil sich die Revision des Runs geändert hat.

## Prüfungen

- `tests/remeasure_test.php`: 12 Runs zu 1000 Bearbeitungen mit 31 technischen Enden, Auswahl über 200 Fälle, jedes
  Hindernis, Bestätigung, Pause, gemischter Ausgang, gleiche Antworten nach Schema 1 und 2, Exporte.
- `tests/remeasure_race_test.php`: vier gleichzeitige Bestätigungen, Prozessabbruch, fremde Sperre, Stopp dazwischen.
- `tests/playwright/remeasure.spec.js`: Bedienung mit Tastatur, schmale Ansicht, Rechte und Sitzungsschlüssel.
- `cli/timeout_recovery_check.php --remeasure`: echter Worker, echtes Zeitlimit, klassisch und adaptiv.
