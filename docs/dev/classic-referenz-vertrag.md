# CLASSIC-Referenz über Kampagnen: wissenschaftlicher Vergleichsvertrag (#198)

Stand: Re-Audit 2026122201 (Build 2026122301). Code: `classes/local/classic_reference.php`, `classes/local/mode_detection.php`,
`research/R/detection.R`.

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
   - Engine: gleicher Git-Commit, sofern beide Läufe einen aufgezeichnet haben. Haben beide keinen (ZIP-Installation),
     ersetzen die aufgezeichneten Versionen jeder Engine-Komponente (`local_catquiz`, `mod_adaptivequiz`) den Commit.
     Zwei fehlende Werte gelten nie als gleich. Hat nur eine Seite einen Commit, ist Gleichheit nicht belegt.
   - Engine-Komponenten: `local_catquiz`, `mod_adaptivequiz` und der Adapter `adaptivequizcatmodel_catquiz`, auf
     beiden Seiten als Version aufgezeichnet und gleich. Manifeste vor 2026122301 nennen den Adapter nicht: Dann gilt
     die Version, die Moodles Upgrade-Protokoll für den Zeitpunkt des Laufs belegt. Gibt es dort keinen Beleg, wird
     nicht verglichen.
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

## Zuordnung

- Höchstens eine aktive Zuordnung je Ziel, durch die Datenbank gehalten: `activetarget` mit eindeutigem Index,
  gesetzt solange aktiv, beim Entzug `NULL`.
- `assign()`, `revoke()`, Purge und Löschen nehmen dieselben Experiment-Sperren in der Reihenfolge der IDs. Während ein
  Experiment gelöscht wird, entsteht keine Zuordnung zu ihm. Ein zweiter Entzug meldet, dass nichts mehr aktiv war.
- Eine Zuordnung, deren Identitäten sich seit dem Zuordnen geändert haben, paart nichts (`changed-since-assignment`).
  Weil der Vergleich jetzt strenger ist (Läufe einzeln, Lab-Notiz, ungerundete Profile), kann eine vor 2026122301
  angelegte Zuordnung nach dem Upgrade ausgesetzt sein. Sie muss dann geprüft und neu zugeordnet werden. Daten
  werden dabei nicht verändert.
