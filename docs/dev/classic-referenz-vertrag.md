# CLASSIC-Referenz über Kampagnen: wissenschaftlicher Vergleichsvertrag (#198)

Stand: Re-Audit 2026122400 (Build 2026122500). Code: `classes/local/classic_reference.php`, `classes/local/pair_facts.php`,
`classes/local/engine_use.php`, `classes/local/mode_detection.php`, `research/R/detection.R`.

## Wann eine Quell-Sitzung Referenz einer Ziel-Sitzung ist

1. **Zelle:** gleiche Bedingungen außer Strategie und Budget (Tier, Modell, Poolvariante, Störstärke, Stratum,
   Schweregrad, Replikation), genau ein CLASSIC-Lauf der Quelle je Bedingung.
2. **Zufall:** beide Läufe RNG-Schema 2, gleicher Master-Seed, gleiche Antwort-Seeds (CRN). Der Seed-Block jedes
   Laufs wird mit Master-Seed und Replikation nachgerechnet. Fehlt er, ist er leer oder passt er nicht, wird nicht
   verglichen (`response-seed-*`); zwei leere Blöcke gelten nicht als gleich.
   **Design:** Modell, Pool-Variante, Rezept und Skalen, Personenschicht, Schweregrad und Fähigkeitseinstellungen sind
   gleich (`DESIGN_FIELDS`). Fehlt ein Pflichtfeld oder steht ein Feld nur auf einer Seite, wird nicht verglichen.
3. **Pool:** Item für Item gleich (kanonischer Schlüssel, Inhalts- und Realisierungs-Fingerprint). Ein Schlüssel,
   der doppelt vorkommt, oder ein Item ohne Fingerprint macht den Pool unvergleichbar.
4. **Skalen:** eins zu eins in beide Richtungen. Ein kanonischer Schlüssel darf nicht zweimal vorkommen, und eine
   Engine-Skala darf nicht hinter zwei Schlüsseln stehen.
5. **Provenienz (fail-closed):**
   - Engine-Commit: Verglichen wird der Commit, unter dem **gespielt** wurde. Er kennt drei Zustände:

     | Zustand | Beleg | Vergleich |
     | --- | --- | --- |
     | Commit bekannt | jede Ausführung hat denselben Commit in ihre Historie geschrieben | nur mit demselben Commit |
     | belegt ohne Git (ZIP-Installation) | jede Ausführung hat „kein Git“ aufgezeichnet; bei älteren Läufen: Das Manifest nennt keinen Commit und Moodles Upgrade-Protokoll belegt, dass seitdem nichts installiert wurde | nur mit einem Lauf im selben Zustand; dann ersetzen die Versionen aller Engine-Komponenten den Commit |
     | unbekannt | alles andere, auch ein `.git`, das sich nicht lesen lässt | nie (`engine-commit-unproven`) |

     Der Commit im Manifest stammt vom **Einrichten** des Laufs. Er steht als `setupgithash` daneben und wird nie als
     gespielter Commit ausgegeben. Das Upgrade-Protokoll belegt Versionen, aber keinen Commit. Ein Lauf von vor Build
     2026122400, der mit einem Git-Checkout der Engine eingerichtet wurde, hat deshalb einen unbekannten Commit. Er kann
     weder Referenz sein noch eine bekommen, bis er neu gespielt wird.
   - Engine-Komponenten: `local_catquiz`, `mod_adaptivequiz` und der Adapter `adaptivequizcatmodel_catquiz`, auf
     beiden Seiten als Version aufgezeichnet und gleich. Manifeste vor 2026122301 nennen den Adapter nicht: Dann gilt
     die Version, die Moodles Upgrade-Protokoll für den Zeitpunkt des Laufs belegt. Gibt es dort keinen Beleg, wird
     nicht verglichen.
   - Gespielte Engine: Das Manifest nennt die Engine beim Einrichten des Laufs. Verglichen wird die, unter der
     tatsächlich gespielt wurde: Jede Ausführung schreibt beim Start und beim Binden Versionen und Commit in ihre
     Historie (`attemptlog.engine`, seit 2026122400). Für ältere Ausführungen belegt Moodles Upgrade-Protokoll, dass
     zwischen Einrichten und letzter Ausführung nichts wechselte. Wechselte die Engine während des Laufs
     (`engine-changed-while-played`) oder gibt es keinen Beleg (`engine-version-unproven`), wird nicht verglichen; die
     Seite nennt den Grund in Worten. Nichts wird nachgetragen oder geraten.
   - Lab (`local_catquizlab`): auf beiden Seiten aufgezeichnet. Eine andere Lab-Version ist für sich **kein**
     Ablehnungsgrund. Was sie an einer Sitzung ändern könnte, wird an der Sitzung selbst geprüft:
     - jede gespeicherte Antwort der Referenz ist die Orakel-Ziehung dieses Builds für Zwilling und Item;
     - der Pool ist Item für Item gleich, die Skalenstruktur eins zu eins;
     - Seeds und RNG-Schema sind gleich.

     Die Differenz steht als `lab-version-differs:QUELLE->ZIEL` in der Zelle und geht in den Hash der Zuordnung ein.
6. **Zwilling:** dieselbe Twin-ID und dasselbe gespeicherte Ground-Truth-Profil, dasselbe Stratum und derselbe
   Schweregrad. Das gilt **je Ziellauf**: Ein Zwilling, der in Lauf A passt und in Lauf B ein anderes Profil hat, ist
   nur für A Referenz.
   - Profile werden exakt verglichen: kanonisch sortierte Schlüssel, Zahlen so, wie sie gespeichert sind, **ohne
     Rundung**. Bis 2026122200 wurde auf 9 Nachkommastellen gerundet; zwei Profile, die sich in irgendeiner
     gespeicherten Stelle unterscheiden, sind jetzt zwei Ground Truths.
7. **Quell-Sitzung:**
   - einzige Sitzung des Zwillings im Quelllauf und nach der Ergebnisregel gültig;
   - beantwortet den **ganzen Pool**, jedes Item genau einmal;
   - jede Antwort ist die Orakel-Ziehung.
8. **Ziel-Sitzung:**
   - jede Antwort unter ihrem Item-Schlüssel und kein Schlüssel zweimal;
   - die gemeinsamen Items tragen dieselben Scores wie die Referenz.
   - Zwei Ziel-Sitzungen desselben Zwillings in einem Kontrast werden **beide** ausgeschlossen (kein First-wins).

## Eine Entscheidung für alle Konsumenten

`classic_reference::decide()` entscheidet je Ziel-Sitzung einmal: `paired` (Referenz aus der Zuordnung),
`paired-within` (eigener CLASSIC-Lauf des Experiments) oder `excluded` mit einem Grund aus `PAIR_REASONS`. Dashboard,
CSV (`baseline_classic`, `baseline_classic_reason`, `baseline_classic_status`, `baseline_classic_assignment`),
Paarliste, Forschungspaket und `detection.R` verwenden diese Entscheidung. Auswahl, Gültigkeitsregel und Schwelle
gelten auch für die Quellseite: Ausschlüsse werden nur für Zwillinge genannt, die die Auswahl betrifft. Hat ein
Zwilling mehrere Quell-Sitzungen, von denen keine eine Spur hat, wird er mit Grund ausgeschlossen.

Welche Engine je Seite belegt ist und wodurch, steht überall gleich: auf der Seite der Zuordnung (`classicref.php`), in der
Paarliste und im Forschungspaket (`targetengine`, `targetengineproof`, `referenceengine`, `referenceengineproof`). Beweisarten:
`history` (Historie der Ausführungen), `upgrade-log` (Moodles Upgrade-Protokoll) oder beides. `detection.R` bricht ab, wenn ein
Paar nicht auf beiden Seiten dieselbe belegte Engine hat.

## Woraus der Vergleich rechnet (#199)

Ob zwei Läufe paaren, entscheidet sich aus Tatsachen je Lauf: Pool, Skalen und Personen; Engine der Ausführungen; Sitzungen,
Antwort für Antwort gegen das Orakel geprüft. `pair_facts` liest sie für alle Läufe zusammen, mit einer festen Zahl von
Abfragen, und behält sie je beendetem Lauf (`ergebnis-snapshots.md`, Art „Tatsachen“). Die Entscheidung selbst, die
Zuordnung und die Rechte werden bei jedem Aufruf neu geprüft und nie gespeichert.

## Zuordnung

- Höchstens eine aktive Zuordnung je Ziel, durch die Datenbank gehalten: `activetarget` mit eindeutigem Index,
  gesetzt solange aktiv, beim Entzug `NULL`.
- `assign()`, `revoke()`, Purge und Löschen nehmen dieselben Experiment-Sperren in der Reihenfolge der IDs. Während ein
  Experiment gelöscht wird, entsteht keine Zuordnung zu ihm. Ein zweiter Entzug meldet, dass nichts mehr aktiv war.
- Eine Zuordnung, deren Identitäten sich seit dem Zuordnen geändert haben, paart nichts (`changed-since-assignment`).
  Seit 2026122400 gehört die gespielte Engine zu den Identitäten: Eine Zuordnung, für deren Läufe sie nicht belegt ist,
  ist nach dem Upgrade ausgesetzt.
  Weil der Vergleich jetzt strenger ist (Läufe einzeln, Lab-Notiz, ungerundete Profile), kann eine vor 2026122301
  angelegte Zuordnung nach dem Upgrade ausgesetzt sein. Sie muss dann geprüft und neu zugeordnet werden. Daten
  werden dabei nicht verändert.
