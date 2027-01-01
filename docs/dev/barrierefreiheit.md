# Barrierefreiheit: was geprüft wird, womit, und was offen ist (#208)

Dies ist eine Liste der Prüfungen, keine Zertifizierung nach WCAG.

## Geprüfte Wege

| Weg | Seiten | Test |
|---|---|---|
| Bibliothek, Editor, Fortschritt, alle Ergebnis-Reiter, Logs, Betrieb, Vergleich | `index.php`, `experiment.php`, `runs.php`, `results.php`, `logs.php`, `operations.php`, `compare.php` | `a11y.spec.js` |
| Import, Bausteine, Sammelstart, CLASSIC-Referenzen, Editor mit Fehler | `import.php`, `presets.php`, `batch.php`, `classicref.php`, `experiment.php` | `a11y_paths.spec.js` |
| Jede Rückfrage vor etwas Unumkehrbarem: Experiment oder Versuchsdurchlauf löschen, fortsetzen, weiterführen, neu beginnen | `experiment.php`, `runs.php` | `a11y_paths.spec.js` |
| Ein Experiment, ein Versuch, Diagnose der Installation, eines Laufs und eines Versuchs, neu messen, Log-Einträge löschen | `runs.php`, `diagnosis.php`, `remeasure.php`, `logcleanup.php` | `a11y_paths.spec.js`, `object_levels.spec.js` |
| Bericht, Vorbereitung, Einstellungen mit abgelehntem Wert, ein Teil, der erst beim Öffnen geladen wird | `report.php`, `index.php`, `results.php` | `a11y_paths.spec.js` |

`a11y_paths.spec.js` prüft auf jedem Weg:

1. axe, WCAG 2.1 A und AA: kein ernster oder kritischer Befund, bei 1280 und bei 320 Pixeln.
2. Tastatur: Tab erreicht jedes Bedienelement, jedes hat einen Namen, der Fokus ist sichtbar.
3. 320 × 640 Pixel (1280 bei 400 % Vergrößerung, zugleich ein Telefon): nichts ragt aus der Seite.
4. Von rechts nach links, mit Moodles gespiegeltem Stylesheet, bei beiden Breiten.
5. Fehler: Das Feld nennt seine Meldung mit `aria-describedby`.
6. Farben: Nichts blendet von einer Farbe in eine andere über (siehe unten).

## Kontrast in jedem Augenblick

Bootstrap blendet Schaltflächen beim Zeigen, Fokussieren und Freigeben über. Dazwischen stehen Schrift und Fläche kurz in fast
derselben Farbe: Gemessen wurden im schlechtesten Bild 1,84:1, 1,24:1 und 3,83:1 statt der nötigen 4,5:1, obwohl Anfang und Ende stimmen.
Auf den Seiten des Plugins sind diese Übergänge deshalb abgeschaltet. Die Farben selbst sind die von Moodle. Der Test misst den
Kontrast während des Wechsels, nicht nur davor und danach.

## Ausnahme

Tabellen und Diagramme dürfen in ihrem eigenen Kasten seitlich scrollen, weil sie zwei Richtungen brauchen (WCAG 1.4.10).
Der Kasten ist mit der Tastatur erreichbar und benannt. Alle Tabellen kommen aus `accessible_table::render()`;
`tests/scrolling_boxes_test.php` lässt keinen anderen Weg zu.

## Die Stelle beim Zurückkommen

Wer eine Seite verlässt und zurückkommt, findet das Element, an dem er war, an derselben Stelle im Fenster, mit Auswahl und Fokus.
Das gilt auch, wenn darüber noch bis zu 8 Sekunden lang Inhalte eintreffen. Sobald jemand selbst scrollt, tippt, klickt oder den
Fokus bewegt, greift die Seite nicht mehr ein. Geprüft in `object_levels.spec.js` (weitere Zeilen und ein 300 Pixel hoher
Nachzügler über der Stelle; erlaubt sind weniger als 150 Pixel Abweichung) und in `worker/test/amd.test.js`.

## Screenreader

`tests/screenreader/orca/` lässt Orca, den Screenreader für Linux, mit Chromium über echte Tasten laufen. Nach jedem Tab muss
das Gesagte Name und Art des Elements enthalten. Dazu kommen: die abgelehnte Einstellung nennt den Grund, die Löschrückfrage
wird vorgelesen, der scrollende Kasten sagt, was er enthält, und ein nachgeladener Teil wird erreicht und angesagt.

```
MOODLE_URL=… MOODLE_ADMIN_PASSWORD=… ORCA_REPORT=orca.json \
    tests/screenreader/orca/listen.sh node tests/screenreader/orca/paths.js
```

Das ist ein Werkzeug der Entwicklungsumgebung, kein Pflichtlauf der CI. NVDA und VoiceOver laufen weiter nur auf Anforderung
(`docs/dev/screenreader-ci.md`).

## Offen

- Automatische Prüfungen finden nicht alles: Ob ein Text verständlich ist oder eine Reihenfolge sinnvoll, beurteilt ein Mensch.
- Orca ist mit Chromium geprüft, nicht mit Firefox. NVDA und VoiceOver haben die Wege dieser Seite nicht gelesen.
- Rechts nach links ist die Richtung der Seite geprüft, nicht eine Übersetzung: Texte gibt es auf Deutsch und Englisch.
- Trifft Inhalt später als 8 Sekunden nach dem letzten Teil ein, hält die Seite die Stelle nicht mehr. Dann bleibt nur, was der
  Browser selbst ausgleicht.
- Was Moodle selbst um die Seite herum zeigt, prüfen diese Tests nicht.
