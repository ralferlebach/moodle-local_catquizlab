# Testabdeckung (#190, #205)

[English](testabdeckung.en.md)

Vorgabe des Betreibers vom 27.12.2026: mindestens 90 % der Zeilen in jeder ausgelieferten Schicht und in der Summe. Keine
Schicht gleicht eine andere aus. Darunter ist die CI rot.

| Schicht | Umfang | Gemessen mit |
|---|---|---|
| Seiten | `*.php` auf oberster Ebene | eigene Site über den Webserver, PHPUnit |
| Klassen | `classes/` | PHPUnit, eigene Site |
| Befehle | `cli/`, soweit ausgeliefert | eigene Site, PHPUnit |
| Installation und Upgrade | `db/` | eigene Site: Neuinstallation, Upgrade ab der ersten Fassung, Deinstallation |
| Worker | `worker/*.js` | Node-Tests, dazu der Code, der in den Browserseiten läuft |
| Seitenskripte | `amd/src/` | dieselben Tests in einem echten Browser |

## Wie gemessen wird

1. **PHPUnit** in der Zelle Moodle 5.3 / PHP 8.3 / PostgreSQL, mit pcov. In der gemessenen Kopie sind die
   `@covers`-Angaben entfernt (`tools/coverage/untarget.sh`): Es zählt, was ein Test ausführt, nicht nur die Klasse, die er
   nennt.
2. **Eine eigene Site** (`tools/coverage/run.sh`): Installation, jede Seite mit jedem Recht, jede Aktion ohne Recht und ohne
   Sitzungsschlüssel, zwei Läufe mit dem echten Worker, alle Befehle, Deinstallation, Upgrade. Jeder Schritt prüft sein
   Ergebnis; ein Fehler macht die Messung rot. Aufruf und Umgebungsvariablen stehen im Kopf des Skripts.
3. **Zusammenführung** (`tools/coverage/report.sh`): ein Bericht aus beidem. Welche Zeilen zählen, bestimmt allein PHPUnit.
4. **Prüfung** (`.github/scripts/coverage_check.py`): Der Bericht stammt von genau diesem Commit, jede produktive Datei steht im
   Nenner, auch eine nie ausgeführte, und jede Schicht erreicht die 90 %.

JavaScript wird im Job „Worker toolchain and unit tests“ gemessen und von `tools/coverage/js.py` geprüft. Gezählt werden Zeilen
mit Code, keine Kommentare.

## Was getrennt ausgewiesen wird

- **Entwicklungsbefehle** unter `cli/` und `worker/watch_progress.js`: Sie erzeugen Prüfdaten oder messen Last, und
  `.gitattributes` hält sie aus dem Release-Archiv. Der Bericht nennt sie mit eigener Zahl. Sie stehen nicht in den 90 %.
- **Zweige** (Branches) gibt es nur für den Worker; pcov misst sie für PHP nicht. Entscheidungen, an denen Rechte, Löschung,
  Steuerung oder Kontosperren hängen, haben deshalb eigene Tests für beide Ausgänge.

## Veröffentlichung

Nach einer grünen Release-CI auf `main` sendet `coverage-publish.yml` den Bericht der ausgelieferten Zeilen an Coveralls; dort liest
ihn das Badge der README. Das ist nur die Veröffentlichung: Gemessen und geprüft wird in der Release-CI, und ein Bericht, den
Coveralls nicht annahm, ändert nichts an den 90 %. Die OpenSSF Scorecard ist etwas anderes: Sie bewertet, wie das Repository geführt
wird, nicht wie viel getestet ist.

## Grenzen

Eine ausgeführte Zeile ist nicht schon eine geprüfte. Deshalb prüfen die Schritte der eigenen Site Zustand und Antwort, nicht nur
den HTTP-Status. Lange Kampagnen, echte Lasten und fremde Server gehören nicht zur Abdeckung; dafür gibt es die
Abnahmeläufe.

## Lokal

`QS_COVERAGE=1` und `QS_COVERAGE_DB=…` in `tools/qs.sh` führen dieselbe Messung aus.
