# Import mehrerer Definitionen und Sammelstart (#195, seit 0.8.1)

## Archivimport

Die Importseite nimmt eine einzelne JSON-Definition (unverändert) oder ein ZIP-Archiv mit mehreren JSON-Definitionen,
auch in Unterordnern. Das Archiv gilt als nicht vertrauenswürdig und wird **als Ganzes** geprüft, bevor etwas gelesen
wird (`archive_import::listing()`), und beim Lesen erneut (`read()` in 64-KiB-Stücken, Abbruch bei mehr Bytes als das
Verzeichnis angibt).

| Grenze | Wert | Folge |
|---|---|---|
| Archivgröße | 10 MiB | Archiv abgelehnt |
| Einträge | 200 | Archiv abgelehnt |
| Einzelne Definition (entpackt) | 1 MiB (`experiment_io::MAX_BYTES`) | Archiv abgelehnt |
| Alle Einträge zusammen (entpackt) | 20 MiB | Archiv abgelehnt |
| Kompressionsverhältnis je Eintrag über 1 KiB | 100 : 1 | Archiv abgelehnt (ZIP-Bombe) |
| Pfad absolut, mit `..`, Laufwerk, Backslash oder Nullbyte | – | Archiv abgelehnt |
| Doppelter Pfad (ohne Groß-/Kleinschreibung) | – | Archiv abgelehnt |
| Symbolische Verknüpfung, Verschlüsselung, defektes Verzeichnis | – | Archiv abgelehnt |
| Läufe eines Versuchsplans (Faktorstufen × Wiederholungen) | 50 000 (`experiment_definition::MAX_RUNS`) | Definition abgelehnt |
| Text oder unendliche Zahl, wo eine Zahl steht | – | Definition abgelehnt |
| Verschachteltes Archiv, andere Dateitypen | – | Eintrag genannt, nicht geöffnet |

Nichts wird ausgeführt, eingebunden oder öffentlich abgelegt: das Archiv liegt im Entwurfsbereich der Person und wird für
die Prüfung in ein Anfrageverzeichnis kopiert, das Moodle mit der Anfrage entfernt.

Jede Definition wird genau wie im Editor und beim Einzelimport geprüft und normalisiert (`experiment_io::inspect()`).
Die Vorschau zeigt je Datei Name, Strategie und Faktoren, Runs, Testbearbeitungen, Befunde, Konflikte mit vorhandenen
Experimenten und gleichnamige Einträge im Archiv, dazu die Summen. Voreinstellung ist nie ein Überschreiben (neu, bei
Namenskonflikt neue Version); „Entwurf ersetzen“ ist nur bei einem Entwurf ohne Runs wählbar. Ungültige Einträge werden
nie gespeichert; ein Teilimport braucht eine ausdrückliche Bestätigung. Jeder gewählte Eintrag wird einzeln in einer
Transaktion gespeichert und in `local_catquizlab_importlog` (Token des Formulars + Pfad und Inhalt) vermerkt: ein
erneutes Absenden, Doppelklick oder Retry speichert nichts doppelt („bereits importiert“). Ein Import startet nichts.

**Bindung an die bestätigte Vorschau (Re-Audit rev2 16.12.2026, seit 2026121700, #195 AK02/AK05).** Die Vorschau trägt
eine Signatur (`archive_import::preview_signature()`, HMAC mit dem Sitzungsschlüssel) über Benutzer, Entwurf, Token und je
Eintrag Pfad, Inhalt (Hash), Konfliktziel, dessen Runs, die angebotenen Modi und Duplikate. Der zweite Schritt liest das
Archiv neu und speichert nur, wenn die Signatur gleich ist und jeder gewählte Modus angeboten ist
(`confirmed_selection()`); sonst nichts, Meldung und neue Vorschau zur erneuten Bestätigung (`previewchanged`,
`modenotoffered`). Angeboten werden nur die jetzt zulässigen Modi: „Entwurf ersetzen“ nur bei `canreplace` (keine Runs
**und** kein Auftrag in der Warteschlange), nicht schon bei „keine Runs“. Das Importprotokoll gehört dem Importierenden:
derselbe Token mit demselben Eintrag eines anderen Benutzers ist `foreign-token`, nicht „bereits importiert“, und nennt
kein Experiment.

## Sammelstart

In der Bibliothek lassen sich Experimente auswählen („Ausgewählte starten …“), das Importergebnis bietet die importierten
an. Die Vorschau nennt Reihenfolge, Runs, Testbearbeitungen und je Experiment, ob es startbar ist. Eine Bestätigung
(POST, Sitzungsschlüssel, Recht `local/catquizlab:execute`) nimmt alle zulässigen in **einer** Transaktion unter der
Warteschlangensperre und dem Zaun an (`execution_queue::accept_batch()`); jede Ablehnung wird einzeln mit Grund
genannt. Ein Sammelstart ist eine gemeinsame Auftragsannahme, keine physische Parallelität: Reihenfolge, Kapazität,
Staffelung und Schutzmechanismen entscheiden, was wann läuft. Während einer globalen Pause werden die Aufträge
angenommen und gehalten, während eines Stopps abgelehnt (#194). Gehaltene oder gestoppte Experimente werden nicht
implizit zurückgesetzt oder fortgesetzt.

## Rechte und Datenschutz

Import: `local/catquizlab:edit`; Start: `local/catquizlab:execute`. Das Importprotokoll enthält Pfad, Experiment, Person
und Zeit, keine Inhalte; es ist im Privacy-Provider beschrieben und wird beim Löschen einer Person anonymisiert.

## Nachweise

`tests/archive_import_test.php` (gefertigte Archive: Traversal, Symlink, verschlüsselt, Bombe, Grenzen, Duplikate,
Retry, Seeds), `tests/global_control_test.php` (Sammelstart unter Pause/Stopp), `tests/behat/import_batch.feature`.
